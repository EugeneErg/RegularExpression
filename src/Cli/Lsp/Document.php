<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Lsp;

use EugeneErg\RegularExpression\Cli\SourceIndex;
use EugeneErg\RegularExpression\Cli\SourceValues;
use EugeneErg\RegularExpression\Integration\FrameworkPatterns;
use EugeneErg\RegularExpression\Integration\LibraryPatterns;
use EugeneErg\RegularExpression\Integration\PatternCalls;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\ErrorHandler\Collecting;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

/**
 * An open file: the patterns in it, and the replacements that refer to groups their patterns lack.
 *
 * @internal
 */
final class Document
{
    /**
     * @var list<Occurrence>
     */
    public array $patterns = [];

    /**
     * @var list<array{int, int, string}> from, to and message
     */
    public array $replacements = [];

    public readonly Text $text;

    public function __construct(public readonly string $uri, string $source, public readonly int|null $version, public readonly PatternCalls $calls = new PatternCalls())
    {
        $this->text = new Text($source);
        // a file being written is seldom whole: what can be read of it is
        $errors = new Collecting();
        $statements = (new ParserFactory())->createForNewestSupportedVersion()->parse($source, $errors) ?? [];
        $statements = (new NodeTraverser(new NameResolver($errors)))->traverse($statements);
        $values = new SourceValues(SourceIndex::of($statements), $statements);
        $visitor = new class($values, $this) extends NodeVisitorAbstract {
            public function __construct(private readonly SourceValues $values, private readonly Document $document)
            {
            }

            public function enterNode(Node $node): null
            {
                $this->values->enter($node);
                $this->document->read($node, $this->values);

                return null;
            }

            public function leaveNode(Node $node): null
            {
                $this->values->leave($node);

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($statements);
    }

    /**
     * Whether a string is the pattern with its delimiters and modifiers.
     */
    private static function reads(string $value, RegularExpression $regex): bool
    {
        $read = self::compiled($value);

        return $read instanceof RegularExpression && (string) $read === (string) $regex;
    }

    private static function compiled(string $source): RegularExpression|RegularExpressionException
    {
        try {
            return RegularExpression::fromPattern($source);
        } catch (RegularExpressionException $exception) {
            return $exception;
        }
    }

    /**
     * The pattern a byte of the file is in.
     */
    public function at(int $offset): Occurrence|null
    {
        foreach ($this->patterns as $pattern) {
            if ($offset >= $pattern->from && $offset <= $pattern->to) {
                return $pattern;
            }
        }

        return null;
    }

    public function read(Node $node, SourceValues $values): void
    {
        if ($node->getAttribute('regexInner') === true) {
            return;
        }

        if ($node instanceof Expr) {
            $made = LibraryPatterns::of($node, $values);

            if ($made !== null) {
                if ($node instanceof MethodCall) {
                    // new RegularExpression('…')->withModifiers('i'): the pattern is the one with the modifiers
                    $node->var->setAttribute('regexInner', true);
                }

                $this->add($node, $made, $made instanceof RegularExpression ? $made->pattern : null);
            }
        }

        $call = $this->calls->of($node, $values);

        if ($call !== null) {
            foreach (PatternCalls::patterns($call, $values) as $source) {
                $this->add($node, self::compiled($source), $source);
            }

            foreach (PatternCalls::replacements($call, $values) as $message) {
                $replacement = $call->replacement ?? $call->pattern;
                $this->replacements[] = [$replacement->getStartFilePos(), $replacement->getEndFilePos() + 1, $message];
            }
        }

        foreach (FrameworkPatterns::of($node, $values) as $pattern) {
            $this->add(
                $node,
                // as Symfony's router compiles a route's part
                $pattern->fragment ? self::compiled('#' . addcslashes($pattern->source, '#') . '#sDu') : self::compiled($pattern->source),
                $pattern->source,
                $pattern->fragment,
                $pattern->note,
            );
        }
    }

    /**
     * @param string|null $written the pattern as the string holds it, null when it is not known
     */
    private function add(Node $node, RegularExpression|RegularExpressionException $regex, string|null $written, bool $fragment = false, string|null $note = null): void
    {
        $bare = $regex instanceof RegularExpression && !$fragment ? $regex->pattern : (string) $written;
        $strings = (new NodeFinder())->findInstanceOf([$node], String_::class);

        foreach ($strings as $string) {
            if ($regex instanceof RegularExpression && !$fragment && self::reads($string->value, $regex)) {
                // as it is written: with the delimiter escaped, https?:\/\/, which the pattern does not have so
                $start = strspn($string->value, " \t\n\r\v\f") + 1;
                $body = substr($string->value, $start, (int) strrpos($string->value, $regex->closeDelimiter) - $start);
                $this->put(new Occurrence($regex, $string->getStartFilePos(), $string->getEndFilePos() + 1, Literal::of($string), $start, $body, true, false, $note));

                return;
            }

            $offset = match (true) {
                $written === null || $written === '' => false,
                $string->value === $written => 0,
                // the string holds the pattern and more: 'required|regex:/…/', '/…/' for fromPattern()
                default => strpos($string->value, $written),
            };
            $inside = $offset === false ? false : strpos($string->value, $bare, $offset);

            // an exception of the library does not say the pattern: the first string is it
            if ($written !== null && $inside === false) {
                continue;
            }

            $this->put(new Occurrence(
                $regex,
                $string->getStartFilePos(),
                $string->getEndFilePos() + 1,
                Literal::of($string),
                (int) $inside,
                $bare,
                false,
                $fragment,
                $note,
            ));

            return;
        }

        // a constant, a concatenation: the place is the call
        $this->put(new Occurrence($regex, $node->getStartFilePos(), $node->getEndFilePos() + 1, null, 0, $bare, false, $fragment, $note));
    }

    private function put(Occurrence $new): void
    {
        foreach ($this->patterns as $old) {
            if ($old->from === $new->from && $old->source === $new->source) {
                return;
            }
        }

        $this->patterns[] = $new;
    }
}
