<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Integration\Checks;
use EugeneErg\RegularExpression\Integration\FrameworkPatterns;
use EugeneErg\RegularExpression\Integration\LibraryPatterns;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use FilesystemIterator;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_keys;
use function array_map;
use function array_values;
use function in_array;
use function is_dir;
use function is_file;
use function sort;
use function str_ends_with;
use function str_starts_with;
use function strtolower;

/**
 * The patterns of a codebase, found in its PHP files without running it, and what the linter and
 * the ReDoS check say of each: preg_* calls, this library's patterns, those Laravel and Symfony keep.
 *
 * @internal
 */
final class Scanner
{
    /**
     * the functions whose first argument is a pattern or an array of them.
     */
    private const PREG = ['preg_match', 'preg_match_all', 'preg_replace', 'preg_replace_callback', 'preg_split', 'preg_grep', 'preg_filter'];

    /**
     * directories not walked into, unless named.
     */
    private const SKIPPED = ['vendor', 'node_modules'];

    private Parser $parser;

    public function __construct(private readonly Checks $checks)
    {
        $this->parser = (new ParserFactory())->createForHostVersion();
    }

    /**
     * The PHP files under the paths, sorted: a file named is read whatever its name.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    public static function files(array $paths): array
    {
        $files = [];

        foreach ($paths as $path) {
            if (is_file($path)) {
                $files[$path] = true;

                continue;
            }

            if (!is_dir($path)) {
                continue;
            }

            $filter = static fn (SplFileInfo $file): bool => $file->isDir()
                ? !str_starts_with($file->getFilename(), '.') && !in_array($file->getFilename(), self::SKIPPED, true)
                : str_ends_with($file->getFilename(), '.php');
            $directory = new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS|FilesystemIterator::UNIX_PATHS);

            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator($directory, $filter)) as $file) {
                $files[$file->getPathname()] = true;
            }
        }

        $found = array_keys($files);
        sort($found);

        return $found;
    }

    /**
     * The string constants of the classes in the code, by lowercased Class::NAME.
     *
     * @param array<Node> $statements
     *
     * @return array<string, string>
     */
    private static function constants(array $statements): array
    {
        $collector = new class() extends NodeVisitorAbstract {
            /**
             * @var array<string, string>
             */
            public array $constants = [];

            public function enterNode(Node $node): null
            {
                if ($node instanceof ClassLike && $node->namespacedName !== null) {
                    foreach ($node->stmts as $statement) {
                        if (!$statement instanceof ClassConst) {
                            continue;
                        }

                        foreach ($statement->consts as $constant) {
                            if ($constant->value instanceof String_) {
                                $this->constants[strtolower($node->namespacedName->toString()) . '::' . $constant->name->toString()] = $constant->value->value;
                            }
                        }
                    }
                }

                return null;
            }
        };
        (new NodeTraverser($collector))->traverse($statements);

        return $collector->constants;
    }

    /**
     * What is found in one file: line, message and kind ("invalid", "redos" or the linter's rule).
     *
     * @return list<array{int, string, string}>
     *
     * @throws Error when the file is not PHP the parser reads
     */
    public function scan(string $code): array
    {
        $statements = $this->parser->parse($code) ?? [];
        $resolver = new NodeTraverser(new NameResolver());
        $statements = $resolver->traverse($statements);

        $values = new SourceValues(self::constants($statements));
        $visitor = new class($values, $this) extends NodeVisitorAbstract {
            /**
             * @var array<string, array{int, string, string}>
             */
            public array $found = [];

            public function __construct(private readonly SourceValues $values, private readonly Scanner $scanner)
            {
            }

            public function enterNode(Node $node): null
            {
                if ($node instanceof ClassLike && $node->namespacedName !== null) {
                    $this->values->class = $node->namespacedName->toString();
                }

                foreach ($this->scanner->check($node, $this->values) as [$message, $kind]) {
                    $this->found[$node->getStartLine() . "\x00" . $message] = [$node->getStartLine(), $message, $kind];
                }

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($statements);

        return array_values($visitor->found);
    }

    /**
     * What is reported of one node: message and kind.
     *
     * @return list<array{string, string}>
     *
     * @internal
     */
    public function check(Node $node, SourceValues $values): array
    {
        if ($node->getAttribute('regexInner') === true) {
            return [];
        }

        $found = [];

        if ($node instanceof Expr) {
            $made = LibraryPatterns::of($node, $values);

            if ($made !== null && $node instanceof MethodCall) {
                // new RegularExpression('…')->withModifiers('i'): the pattern is the one with the modifiers
                $node->var->setAttribute('regexInner', true);
            }

            $found = $made === null ? [] : $this->checks($made);
        }

        if ($node instanceof FuncCall) {
            foreach ($this->pregPatterns($node, $values) as $pattern) {
                try {
                    $found = [...$found, ...$this->checks(RegularExpression::fromPattern($pattern))];
                } catch (RegularExpressionException $exception) {
                    $found[] = [$pattern . ': ' . Checks::invalid($exception), 'invalid'];
                }
            }
        }

        foreach (FrameworkPatterns::of($node, $values) as $pattern) {
            $found = [...$found, ...$this->checks->framework($pattern)];
        }

        return $found;
    }

    /**
     * @return list<array{string, string}>
     */
    private function checks(RegularExpression|RegularExpressionException $regex): array
    {
        if ($regex instanceof RegularExpressionException) {
            return [[Checks::invalid($regex), 'invalid']];
        }

        try {
            $found = $this->checks->lint($regex);

            foreach ($this->checks->reDoS($regex) as $message) {
                $found[] = [$message, 'redos'];
            }

            return $found;
        } catch (RegularExpressionException $exception) {
            return [[Checks::invalid($exception), 'invalid']];
        }
    }

    /**
     * @return list<string>
     */
    private function pregPatterns(FuncCall $call, SourceValues $values): array
    {
        // preg_match(...): a callable made of the function, with no pattern yet
        $function = $call->name;

        if (!$function instanceof Name || $call->isFirstClassCallable()) {
            return [];
        }

        $name = strtolower($function->getLast());
        $first = $call->getArgs()[0] ?? null;

        if ($first === null || $first->unpack || $first->name !== null && $first->name->toString() !== 'pattern') {
            return [];
        }

        if ($name === 'preg_replace_callback_array') {
            $arrays = $values->arrays($first->value);

            return $arrays === [] ? [] : array_map('strval', array_keys($arrays[0]));
        }

        if (!in_array($name, self::PREG, true)) {
            return [];
        }

        $strings = $values->strings($first->value);

        if ($strings !== []) {
            return $strings;
        }

        $arrays = in_array($name, ['preg_replace', 'preg_replace_callback', 'preg_filter'], true) ? $values->arrays($first->value) : [];

        return $arrays === [] ? [] : array_values($arrays[0]);
    }
}
