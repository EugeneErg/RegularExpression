<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Integration\Checks;
use EugeneErg\RegularExpression\Integration\FrameworkPatterns;
use EugeneErg\RegularExpression\Integration\LibraryPatterns;
use EugeneErg\RegularExpression\Integration\PatternCall;
use EugeneErg\RegularExpression\Integration\PatternCalls;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use FilesystemIterator;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_filter;
use function array_keys;
use function array_values;
use function in_array;
use function is_dir;
use function is_file;
use function preg_match;
use function sort;
use function sprintf;
use function str_ends_with;
use function str_starts_with;

use const FNM_NOESCAPE;

/**
 * The patterns of a codebase, found in its PHP files without running it, and what the linter and
 * the ReDoS check say of each: those given to calls, this library's, those Laravel and Symfony keep.
 *
 * @internal
 */
final class Scanner
{
    /**
     * directories not walked into, unless named.
     */
    private const SKIPPED = ['vendor', 'node_modules'];

    private Parser $parser;

    private SourceIndex $index;

    public function __construct(private readonly Checks $checks)
    {
        $this->parser = (new ParserFactory())->createForNewestSupportedVersion();
        $this->index = new SourceIndex();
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
                // a directory reached by a link is not walked into
                if ($file->isFile()) {
                    $files[$file->getPathname()] = true;
                }
            }
        }

        $found = array_keys($files);
        sort($found);

        return $found;
    }

    /**
     * The files but those left out: "tests" is every directory or file of that name, "src/Legacy" that one,
     * written as the reports write it, and * stands for any characters.
     *
     * @param list<string> $files
     * @param list<string> $excluded
     *
     * @return list<string>
     */
    public static function without(array $files, array $excluded): array
    {
        $plain = static fn (string $path): string => (string) preg_replace('{^(?:\\./+)++}', '', str_replace('\\', '/', $path));
        $excluded = array_map(static fn (string $path): string => rtrim($plain($path), '/'), $excluded);

        return array_values(array_filter($files, static function (string $file) use ($plain, $excluded): bool {
            $path = '';

            foreach (explode('/', $plain($file)) as $index => $name) {
                $path .= ($index === 0 ? '' : '/') . $name;

                foreach ($excluded as $one) {
                    if ($name !== '' && fnmatch($one, str_contains($one, '/') ? $path : $name, FNM_NOESCAPE)) {
                        return false;
                    }
                }
            }

            return true;
        }));
    }

    /**
     * Reads the constants of a file, for the patterns other files keep in them.
     */
    public function learn(string $code): void
    {
        if (preg_match('{\\bconst\\b}i', $code) !== 1) {
            return;
        }

        try {
            $this->index->add($this->parse($code));
        } catch (Error) {
            // said when the file is scanned
        }
    }

    /**
     * What is found in one file: line, message, kind and severity; the kind: "invalid", "redos", "replacement", the linter's rule,
     * or "unread", a call whose pattern is known only at run time.
     *
     * @return list<array{int, string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>
     *
     * @throws Error when the file is not PHP the parser reads
     */
    public function scan(string $code): array
    {
        $statements = $this->parse($code);
        $this->index->add($statements);
        $values = new SourceValues($this->index, $statements);
        $visitor = new class($values, $this) extends NodeVisitorAbstract {
            /**
             * @var array<string, array{int, string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>
             */
            public array $found = [];

            public function __construct(private readonly SourceValues $values, private readonly Scanner $scanner)
            {
            }

            public function enterNode(Node $node): null
            {
                $this->values->enter($node);

                foreach ($this->scanner->check($node, $this->values) as [$message, $kind, $severity]) {
                    $this->found[$node->getStartLine() . "\x00" . $message] = [$node->getStartLine(), $message, $kind, $severity];
                }

                return null;
            }

            public function leaveNode(Node $node): null
            {
                $this->values->leave($node);

                return null;
            }
        };
        (new NodeTraverser($visitor))->traverse($statements);
        $ignored = Ignored::of($code);

        return array_values(array_filter($visitor->found, static fn (array $found): bool => !$ignored->covers($found[0], $found[2])));
    }

    /**
     * What is reported of one node: message, kind and severity.
     *
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>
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

        $call = $this->checks->call($node, $values);

        if ($call !== null) {
            $found = [...$found, ...$this->checks->patterns($call, $values)];

            if ($call->kind !== PatternCall::MAYBE && PatternCalls::patterns($call, $values) === []) {
                $partly = $this->checks->partly($call, $values->supposing(...));
                $found = [...$found, ...$partly ?? [[sprintf('the pattern given to %s() is known only at run time', $call->name), 'unread', Finding::INFO]]];
            }
        }

        foreach (FrameworkPatterns::of($node, $values) as $pattern) {
            $found = [...$found, ...$this->checks->framework($pattern)];
        }

        return $found;
    }

    /**
     * @return array<Node>
     *
     * @throws Error
     */
    private function parse(string $code): array
    {
        return (new NodeTraverser(new NameResolver()))->traverse($this->parser->parse($code) ?? []);
    }

    /**
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>
     */
    private function checks(RegularExpression|RegularExpressionException $regex): array
    {
        if ($regex instanceof RegularExpressionException) {
            return [[Checks::invalid($regex), 'invalid', Finding::ERROR]];
        }

        try {
            $found = $this->checks->lint($regex);

            return [...$found, ...$this->checks->reDoS($regex)];
        } catch (RegularExpressionException $exception) {
            return [[Checks::invalid($exception), 'invalid', Finding::ERROR]];
        }
    }
}
