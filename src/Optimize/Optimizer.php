<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\Optimize\Passes\Branches;
use EugeneErg\RegularExpression\Optimize\Passes\Characters;
use EugeneErg\RegularExpression\Optimize\Passes\Classes;
use EugeneErg\RegularExpression\Optimize\Passes\Digits;
use EugeneErg\RegularExpression\Optimize\Passes\Groups;
use EugeneErg\RegularExpression\Optimize\Passes\LazyEnd;
use EugeneErg\RegularExpression\Optimize\Passes\Modifiers;
use EugeneErg\RegularExpression\Optimize\Passes\Quantifiers;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Context;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Transformer;
use EugeneErg\RegularExpression\Syntax\Walker;
use EugeneErg\RegularExpression\Text\Utf8;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Throwable;

use function array_map;
use function array_unique;
use function array_values;
use function hrtime;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function preg_replace_callback;
use function sprintf;
use function str_contains;
use function strlen;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Writes a pattern shorter without changing what it matches, by its passes. The passes run
 * together, and are kept only when PCRE matches the same on strings made from both patterns,
 * groups included; when it does not, they are tried one at a time and those that change what the
 * pattern matches are left out.
 *
 *     Optimizer::default()->optimize($regex);
 *     Optimizer::default()->without('lazy end')->optimize($regex);
 *     Optimizer::default()->with(new MyPass())->optimize($regex);
 */
final class Optimizer
{
    /**
     * how far a proof goes before strings are tried instead.
     */
    private const STEPS = 50_000;

    /**
     * @var list<Pass>
     */
    private array $passes;

    /**
     * @var list<string>
     */
    private array $changes = [];

    public function __construct(Pass ...$passes)
    {
        $this->passes = array_values($passes);
    }

    /**
     * The optimizer with the passes of the library.
     */
    public static function default(): self
    {
        return new self(...self::passes());
    }

    /**
     * The passes of the library, in the order they rewrite a node in.
     *
     * @return list<Pass>
     */
    public static function passes(): array
    {
        return [
            new Branches(),
            new Characters(),
            new Groups(),
            new Quantifiers(),
            new LazyEnd(),
            new Classes(),
            new Digits(),
            new Modifiers(),
        ];
    }

    /**
     * The pattern with (*NO_JIT) in front: PHP keeps a compiled pattern with the JIT setting of its
     * first use, and a pattern the JIT compiled may run out of JIT stack where the interpreter does
     * not, so two patterns are compared the same way only when neither can come from that cache.
     */
    public static function withoutJit(RegularExpression $regex): string
    {
        return $regex->openDelimiter . '(*NO_JIT)' . substr((string) $regex, strlen($regex->openDelimiter));
    }

    /**
     * Whether PCRE matches the same with both patterns: on strings made from each, near misses
     * of each, and a few plain ones; every match with its groups and offsets.
     */
    public static function equivalent(RegularExpression $original, RegularExpression $optimized): bool
    {
        $generator = new StringGenerator(attempts: 20, randomizer: new Randomizer(new Mt19937(1)), maxLength: 2000);
        $subjects = ['', 'a', 'ab', "a\nb\n", '0123456789', 'The quick brown fox', 'aaaaaaaaaa'];

        // strings for half a second at most: a pattern of many calls and conditions is slow to make strings for
        $deadline = hrtime(true) + 500_000_000;

        foreach ([$original, $optimized] as $regex) {
            for ($i = 0; $i < 25 && hrtime(true) < $deadline; ++$i) {
                foreach ([$generator->generate(...), $generator->generateNonMatching(...), $generator->generateContaining(...)] as $make) {
                    try {
                        $subjects[] = $make($regex);
                    } catch (Throwable) {
                    }
                }
            }
        }

        $jit = ini_get('pcre.jit');
        ini_set('pcre.jit', '0');

        try {
            foreach ($subjects as $subject) {
                $a = @preg_match_all(self::withoutJit($original), $subject, $first, PREG_OFFSET_CAPTURE);
                $b = @preg_match_all(self::withoutJit($optimized), $subject, $second, PREG_OFFSET_CAPTURE);

                if ($a !== $b || $first !== $second) {
                    return false;
                }
            }
        } finally {
            ini_set('pcre.jit', $jit === false ? '1' : $jit);
        }

        return true;
    }

    /**
     * The tree writes a pattern that means the same in every mode: spaces and # escaped, - and ^
     * escaped wherever they stand in a class, \g{1} for \1. Out of x mode, and where it is safe,
     * the escapes go.
     */
    private static function tidy(string $pattern, string $modifiers, string $delimiter): string
    {
        $even = '(?<!\\\\)((?:\\\\\\\\)*+)';

        if (!str_contains($modifiers, 'x') && preg_match('{\\(\\?[\\w^-]*x}', $pattern) !== 1) {
            $pattern = (string) preg_replace('{' . $even . '\\\\( |' . ($delimiter === '#' ? '(?!)' : '\\#') . ')}', '$1$2', $pattern);
        }

        $pattern = (string) preg_replace(
            ['{' . $even . '\\[(\\^?)\\\\-}', '{' . $even . '\\\\-\\]}', '{' . $even . '\\\\g\\{([1-9])\\}(?![0-9])}'],
            ['$1[$2-', '$1-]', '$1\\\\$2'],
            $pattern,
        );

        // characters that cannot be seen are written as \x{…}, never as they are
        return str_contains($modifiers, 'u') ? (string) preg_replace_callback(
            '{(?![ ])[' . Facts::INVISIBLE . ']}u',
            static fn (array $match): string => sprintf('\\x{%x}', Utf8::ord($match[0])),
            $pattern,
        ) : $pattern;
    }

    /**
     * Whether both match the same, proven; null when the proof is out of reach.
     */
    private static function proven(RegularExpression $original, RegularExpression $optimized): bool|null
    {
        return (new Comparer(self::STEPS))->same($original, $optimized)->holds;
    }

    /**
     * The optimizer with these passes too, after its own.
     */
    public function with(Pass ...$passes): self
    {
        $optimizer = clone $this;
        $optimizer->passes = [...$this->passes, ...array_values($passes)];

        return $optimizer;
    }

    /**
     * The optimizer without the passes of these names.
     */
    public function without(string ...$names): self
    {
        $optimizer = clone $this;
        $optimizer->passes = [];

        foreach ($this->passes as $pass) {
            if (!in_array($pass->name(), $names, true)) {
                $optimizer->passes[] = $pass;
            }
        }

        return $optimizer;
    }

    /**
     * @throws RegularExpressionException
     */
    public function optimize(RegularExpression $regex): Optimization
    {
        $all = $this->rewrite($regex, $this->passes);

        if ((string) $all[0] === (string) $regex) {
            return new Optimization($regex, $all[0], $all[1], true);
        }

        $proven = self::proven($regex, $all[0]);

        if ($proven ?? self::equivalent($regex, $all[0])) {
            return new Optimization($regex, $all[0], $all[1], $proven === true);
        }

        // some pass changes what the pattern matches: keep the passes that do not
        $kept = [];
        $result = [$regex, []];
        $resultProven = true;

        foreach ($this->passes as $pass) {
            $try = $this->rewrite($regex, [...$kept, $pass]);

            if ((string) $try[0] === (string) $result[0]) {
                continue;
            }

            $proven = self::proven($regex, $try[0]);

            if ($proven ?? self::equivalent($regex, $try[0])) {
                $kept[] = $pass;
                $result = $try;
                $resultProven = $proven === true;
            }
        }

        return new Optimization($regex, $result[0], $result[1], $resultProven);
    }

    /**
     * The pattern rewritten by the passes, and what they changed.
     *
     * @param list<Pass> $passes
     *
     * @return array{RegularExpression, list<string>}
     *
     * @throws RegularExpressionException
     */
    private function rewrite(RegularExpression $regex, array $passes): array
    {
        $tree = $regex->syntaxTree();
        $this->changes = [];
        $scope = new Scope(
            $regex,
            $regex->isUtf(),
            Walker::any($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Subroutine
                || ($node instanceof Conditional && $node->condition === 'DEFINE')),
        );
        $record = function (string $change): void {
            $this->changes[] = $change;
        };

        $body = Transformer::transform($tree, static function (SyntaxNode $node, Context $context) use ($passes, $scope, $record): SyntaxNode|null {
            $step = new Step($context, $scope, $record);

            foreach ($passes as $pass) {
                if ($pass instanceof NodePass) {
                    $node = $pass->rewrite($node, $step);

                    if ($node === null) {
                        return null;
                    }
                }
            }

            return $node;
        }, $regex->modifiers)->body;
        $options = implode('', array_map(strval(...), $tree->options));
        $modifiers = $regex->modifiers;
        $step = new Step(new Context(), $scope, $record);

        foreach ($passes as $pass) {
            if ($pass instanceof ModifierPass) {
                $modifiers = $pass->rewriteModifiers($modifiers, $step);
            }
        }

        $pattern = $options . $body;

        if ($pattern === (string) $tree && $modifiers === $regex->modifiers) {
            return [$regex, []];
        }

        $pattern = self::tidy($pattern, $modifiers, $regex->openDelimiter);

        try {
            $result = new RegularExpression($pattern, $modifiers, $regex->openDelimiter);
        } catch (RegularExpressionException) {
            // {…} needs its braces balanced: [^{] is not
            $result = new RegularExpression($pattern, $modifiers);
        }

        return [$result, array_values(array_unique($this->changes))];
    }
}
