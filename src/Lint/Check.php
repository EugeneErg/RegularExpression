<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

use Closure;
use EugeneErg\RegularExpression\Syntax\Context;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;
use EugeneErg\RegularExpression\Text\Utf8;

use function count;
use function str_replace;
use function strlen;

/**
 * What a rule is given: where the node is, what is known of the pattern, and where to report.
 */
final readonly class Check
{
    /**
     * @param Closure(Finding): void $sink
     * @param SyntaxNode|null $node the node being checked, null for the pattern as a whole
     */
    public function __construct(public Context $context, public Scope $scope, private Closure $sink, private SyntaxNode|null $node = null)
    {
    }

    private static function text(SyntaxNode|ClassItem $node): string
    {
        return $node instanceof SyntaxNode ? (string) $node : $node->toClassString();
    }

    /**
     * @param Finding::ERROR|Finding::INFO|Finding::WARNING $severity
     * @param string $part the part of the pattern it is about, as the syntax tree writes it
     * @param string|null $fix what to write instead of the part
     * @param array{int, int}|null $place where the part is, offset and length in code points, when the rule knows;
     *                                    it is looked for around the node otherwise
     */
    public function report(string $code, string $severity, string $message, string $part, string|null $fix = null, array|null $place = null): void
    {
        // a modifier is outside the pattern
        $place ??= $code === 'modifier.unused' ? null : $this->place($part);
        ($this->sink)(new Finding($code, $severity, $message, str_replace("\0", '\\0', $part), $fix, $place[0] ?? null, $place[1] ?? null));
    }

    /**
     * Where a node was written, for report().
     *
     * @return array{int, int}|null
     */
    public function at(SyntaxNode|ClassItem $node): array|null
    {
        $position = $this->scope->tree->positions->of($node);

        return $position === null ? null : [$position->offset, $position->length];
    }

    /**
     * Where the part was written: the node itself, one inside it, one beside it, then anywhere in the pattern
     * if it is there once.
     *
     * @return array{int, int}|null
     */
    private function place(string $part): array|null
    {
        $positions = $this->scope->tree->positions;

        foreach ([$this->node, $this->context->parent()] as $near) {
            $found = null;

            if ($near !== null) {
                Walker::any($near, static function (SyntaxNode|ClassItem $node) use ($part, &$found): bool {
                    $found = self::text($node) === $part ? $node : null;

                    return $found !== null;
                });
            }

            $position = $found === null ? null : $positions->of($found);

            if ($position !== null) {
                return [$position->offset, $position->length];
            }
        }

        $places = [];
        Walker::any($this->scope->tree->body, static function (SyntaxNode|ClassItem $node) use ($part, $positions, &$places): bool {
            $position = self::text($node) === $part ? $positions->of($node) : null;

            if ($position !== null) {
                $places[$position->offset . ' ' . $position->length] = [$position->offset, $position->length];
            }

            return false;
        });

        if (count($places) === 1) {
            return array_values($places)[0];
        }

        // several nodes in a row, as \d\d\d
        $source = $this->scope->regex->pattern;

        if ($places !== [] || $part === '' || substr_count($source, $part) !== 1) {
            return null;
        }

        $before = substr($source, 0, (int) strpos($source, $part));

        return preg_match('//u', $source) === 1 ? [Utf8::length($before), Utf8::length($part)] : [strlen($before), strlen($part)];
    }
}
