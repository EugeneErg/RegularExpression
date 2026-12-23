<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\ReDoS\Vulnerability;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Text\Utf8;
use InvalidArgumentException;
use PhpParser\Node;

use function count;
use function in_array;
use function json_encode;
use function ord;
use function preg_replace;
use function sprintf;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The messages the analysers report about a pattern, the same for PHPStan and Psalm. Each is a
 * message and a kind: "invalid", "reDoS", or the linter's rule.
 *
 * @internal
 */
final class Checks
{
    /**
     * the rules a part of a route's pattern has no say in: its modifiers and anchors are the router's.
     */
    private const NOT_FOR_FRAGMENTS = ['modifier.unused', 'anchor.dollarNewline'];

    /**
     * the steps given to the proof that a fix matches the same.
     */
    private const STEPS = 20_000;

    /**
     * @var array<string, list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>> the reports for each pattern checked
     */
    private array $checked = [];

    /**
     * @var array<string, list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>> the reports for each pattern a test is made with
     */
    private array $tests = [];

    private readonly Linter $linter;

    private readonly PatternCalls $calls;

    /**
     * @param list<string> $without the codes of the findings not reported, such as "class.single"
     * @param string|null $php the PHP versions the project runs on, as in composer.json: ">=8.1"; null: not judged
     * @param list<string> $calls the calls of the project's own that are given a pattern: "App\Str::matches#1"
     *
     * @throws InvalidArgumentException $php is no constraint, or one of $calls names no call
     */
    public function __construct(
        public readonly bool $lint = true,
        public readonly bool $simplifications = false,
        public readonly bool $reDoS = true,
        public readonly float $reDoSSeconds = 1.0,
        public readonly array $without = [],
        string|null $php = null,
        array $calls = [],
    ) {
        $this->calls = new PatternCalls($calls);
        $linter = Linter::default()->without(...$without);
        $this->linter = $php === null || $php === '' ? $linter : $linter->forPhp(PhpRange::of($php));
    }

    public static function invalid(RegularExpressionException $exception): string
    {
        return 'Invalid regular expression: ' . preg_replace('{^preg_match\\(\\): }', '', $exception->getMessage()) . '.';
    }

    /**
     * A pattern as it is said in a message: on one line, not longer than reads, bytes that are no text as \xHH.
     */
    public static function shown(string $pattern): string
    {
        $shown = (string) preg_replace('{[ \\t]*+[\\r\\n]\\s*+}', ' ', $pattern);

        if (preg_match('{^.*+$}Dsu', $shown) !== 1) {
            $shown = (string) preg_replace_callback('{[\\x80-\\xFF]}', static fn (array $byte): string => sprintf('\\x%02X', ord($byte[0])), $shown);
        }

        return Utf8::length($shown) > 120 ? Utf8::substring($shown, 0, 100) . '…' . Utf8::substring($shown, -15) : $shown;
    }

    private static function finding(Finding $finding): string
    {
        $message = sprintf('%s, at %s.', $finding->message, self::shown($finding->part));

        if ($finding->fix !== null) {
            $message .= $finding->fix === '' ? ' It can be left out.' : sprintf(' Write %s instead.', self::shown($finding->fix));
        }

        return $message;
    }

    /**
     * The repeat made possessive avoids it: whether the pattern then matches the same is proven where it can be.
     */
    private static function remedy(RegularExpression $regex, Vulnerability $vulnerability): string
    {
        $utf8 = str_contains($regex->modifiers, 'u');
        $before = $utf8 ? Utf8::substring($regex->pattern, 0, $vulnerability->offset) : substr($regex->pattern, 0, $vulnerability->offset);
        $after = $utf8
            ? Utf8::substring($regex->pattern, $vulnerability->offset + $vulnerability->length)
            : substr($regex->pattern, $vulnerability->offset + $vulnerability->length);

        try {
            $same = (new Comparer(self::STEPS))->same($regex, new RegularExpression($before . $vulnerability->fix . $after, $regex->modifiers))->holds;
        } catch (RegularExpressionException) {
            $same = null;
        }

        return match ($same) {
            true => sprintf('Write %s: it avoids that and matches the same.', self::shown($vulnerability->fix)),
            false => 'The repeat has to give characters back, so a possessive one would not match the same: write the pattern another way.',
            null => sprintf('%s avoids it, if the repeat never has to give characters back.', self::shown($vulnerability->fix)),
        };
    }

    /**
     * @param int $more the other parts of the pattern found
     */
    private static function vulnerability(RegularExpression $regex, Vulnerability $vulnerability, int $more): string
    {
        $length = Utf8::length($vulnerability->attack);
        $attack = $length > 40
            ? Utf8::substring($vulnerability->attack, 0, 20) . '…' . Utf8::substring($vulnerability->attack, -10)
            : $vulnerability->attack;

        return sprintf(
            '%s can backtrack without end (%s ReDoS) at %s: %s. An input of %d characters exhausts the backtrack limit%s: %s. %s%s',
            self::shown((string) $regex),
            $vulnerability->kind,
            self::shown($vulnerability->part),
            $vulnerability->reason,
            $length,
            $vulnerability->jit ? '' : ', without the JIT',
            json_encode($attack, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),
            self::remedy($regex, $vulnerability),
            $more === 0 ? '' : sprintf(' So can %d more of its parts.', $more),
        );
    }

    /**
     * The worst of the repeats PCRE gives up on: one for which a text of ordinary length is enough, or, when the
     * notes are asked for, one that takes thousands of characters.
     *
     * @return list<array{string, string, Finding::INFO|Finding::WARNING}> message, "redos" and severity
     *
     * @throws RegularExpressionException
     */
    public function reDoS(RegularExpression $regex): array
    {
        if (!$this->reDoS) {
            return [];
        }

        $found = (new Detector())->find($regex, $this->reDoSSeconds);
        usort($found, static fn (Vulnerability $one, Vulnerability $other): int => $one->shortest <=> $other->shortest);

        if ($found === [] || !$found[0]->isLikely() && !$this->simplifications) {
            return [];
        }

        return [[self::vulnerability($regex, $found[0], count($found) - 1), 'redos', $found[0]->isLikely() ? Finding::WARNING : Finding::INFO]];
    }

    /**
     * The errors and likely mistakes, and the notes when asked for; ReDoS is not among them.
     *
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}> message, rule and severity
     *
     * @throws RegularExpressionException
     */
    public function lint(RegularExpression $regex): array
    {
        if (!$this->lint) {
            return [];
        }

        $source = self::shown((string) $regex);
        $found = [];

        foreach ($this->linter->lint($regex, 0) as $finding) {
            if ($finding->severity !== Finding::INFO || $this->simplifications) {
                $found[] = [sprintf('%s: %s', $source, self::finding($finding)), $finding->rule, $finding->severity];
            }
        }

        return $found;
    }

    /**
     * The call the node is, when it is one that is given a pattern.
     */
    public function call(Node $node, Values $values): PatternCall|null
    {
        return $this->calls->of($node, $values);
    }

    /**
     * A call given patterns: whether they compile, the linter, ReDoS, the references in its replacements.
     *
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}> message, kind and severity; the kind: "invalid", "redos", "replacement", "quote.delimiter", "test.always" or the linter's rule
     */
    public function patterns(PatternCall $call, Values $values): array
    {
        $found = [];

        foreach (PatternCalls::patterns($call, $values) as $pattern) {
            $found = [...$found, ...$this->checked["preg\0" . $pattern] ??= $this->checkPreg($pattern)];
        }

        if ($this->lint && $call->test) {
            foreach (PatternCalls::patterns($call, $values) as $pattern) {
                foreach ($this->tests["{$call->name}\0{$pattern}"] ??= Tests::of($call->name, $pattern) as [$message, $kind, $severity]) {
                    if (!in_array($kind, $this->without, true)) {
                        $found[] = [$message, $kind, $severity];
                    }
                }
            }
        }

        if ($this->lint && !in_array('quote.delimiter', $this->without, true)) {
            foreach (PatternCalls::quoting($call, $values) as $message) {
                $found[] = [$message, 'quote.delimiter', Finding::WARNING];
            }
        }

        if ($this->lint && !in_array('replacement', $this->without, true)) {
            foreach (PatternCalls::replacements($call, $values) as $message) {
                $found[] = [$message, 'replacement', Finding::WARNING];
            }
        }

        return $found;
    }

    /**
     * A pattern a framework keeps: whether it compiles, the linter, ReDoS.
     *
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}> message, with where the pattern is, kind and severity
     */
    public function framework(FrameworkPattern $pattern): array
    {
        $key = ($pattern->fragment ? 'f' : 'p') . ($pattern->note === null ? '' : 'n') . $pattern->where . "\0" . $pattern->source;

        return $this->checked[$key] ??= $this->checkFramework($pattern);
    }

    /**
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>
     */
    private function checkPreg(string $pattern): array
    {
        try {
            $regex = RegularExpression::fromPattern($pattern);

            return [...$this->lint($regex), ...$this->reDoS($regex)];
        } catch (RegularExpressionException $exception) {
            return [[self::shown($pattern) . ': ' . self::invalid($exception), 'invalid', Finding::ERROR]];
        }
    }

    /**
     * @return list<array{string, string, Finding::ERROR|Finding::INFO|Finding::WARNING}>
     */
    private function checkFramework(FrameworkPattern $pattern): array
    {
        $prefix = sprintf('%s %s: ', $pattern->where, self::shown($pattern->source));

        try {
            // a route's part is compiled by Symfony's router as {^…(?P<name>part)…$}sDu, its ^ and $ taken off;
            // it is checked anchored, as the route anchors it
            $regex = $pattern->fragment
                ? new RegularExpression('^(?:' . preg_replace(['{^(?:\\^|\\\\A)}', '{(?<!\\\\)(?:\\$|\\\\[zZ])$}'], '', $pattern->source) . ')$', 'sDu', '#')
                : RegularExpression::fromPattern($pattern->source);
            $findings = $this->linter->lint($regex, $this->reDoS ? $this->reDoSSeconds : 0);
        } catch (RegularExpressionException $exception) {
            // an offset in the route's pattern is not one in the part
            $message = $pattern->note ?? 'invalid regular expression: ' . preg_replace(['{^preg_match\\(\\): }', $pattern->fragment ? '{ at offset \\d+$}' : '{(?!)}'], '', $exception->getMessage());

            return [[$prefix . $message . '.', 'invalid', Finding::ERROR]];
        }

        $found = [];

        foreach ($findings as $finding) {
            // the route's own ^(?:…)$ around a part is not the part's
            if (!$this->lint && $finding->rule !== 'redos'
                || $pattern->fragment && $finding->rule === 'group.redundant' && $finding->part === (string) $regex->syntaxTree()->body->branches[0]->items[1]
                || $finding->severity === Finding::INFO && !$this->simplifications
                || $pattern->fragment && in_array($finding->rule, self::NOT_FOR_FRAGMENTS, true)) {
                continue;
            }

            $found[] = [$prefix . self::finding($finding), $finding->rule, $finding->severity];
        }

        return $found;
    }
}
