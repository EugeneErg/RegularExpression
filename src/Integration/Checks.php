<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Integration;

use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\ReDoS\Vulnerability;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Text\Utf8;
use InvalidArgumentException;
use PhpParser\Node\Expr\FuncCall;

use function in_array;
use function json_encode;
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
     * @var array<string, list<array{string, string}>> the reports for each pattern checked
     */
    private array $checked = [];

    private readonly Linter $linter;

    /**
     * @param list<string> $without the codes of the findings not reported, such as "class.single"
     * @param string|null $php the PHP versions the project runs on, as in composer.json: ">=8.1"; null: not judged
     *
     * @throws InvalidArgumentException $php is no constraint
     */
    public function __construct(
        public readonly bool $lint = true,
        public readonly bool $simplifications = false,
        public readonly bool $reDoS = true,
        public readonly float $reDoSSeconds = 1.0,
        public readonly array $without = [],
        string|null $php = null,
    ) {
        $linter = Linter::default()->without(...$without);
        $this->linter = $php === null || $php === '' ? $linter : $linter->forPhp(PhpRange::of($php));
    }

    public static function invalid(RegularExpressionException $exception): string
    {
        return 'Invalid regular expression: ' . preg_replace('{^preg_match\\(\\): }', '', $exception->getMessage()) . '.';
    }

    private static function finding(Finding $finding): string
    {
        $message = sprintf('%s, at %s.', $finding->message, $finding->part);

        if ($finding->fix !== null) {
            $message .= $finding->fix === '' ? ' It can be left out.' : sprintf(' Write %s instead.', $finding->fix);
        }

        return $message;
    }

    private static function vulnerability(string $source, Vulnerability $vulnerability): string
    {
        $length = Utf8::length($vulnerability->attack);
        $attack = $length > 40
            ? Utf8::substring($vulnerability->attack, 0, 20) . '…' . Utf8::substring($vulnerability->attack, -10)
            : $vulnerability->attack;

        return sprintf(
            '%s can backtrack without end (%s ReDoS) at %s: %s. An input of %d characters exhausts the backtrack limit: %s. %s avoids it, if the repeat never has to give characters back.',
            $source,
            $vulnerability->kind,
            $vulnerability->part,
            $vulnerability->reason,
            $length,
            json_encode($attack, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR),
            $vulnerability->fix,
        );
    }

    /**
     * @return list<string>
     *
     * @throws RegularExpressionException
     */
    public function reDoS(RegularExpression $regex): array
    {
        if (!$this->reDoS) {
            return [];
        }

        $source = (string) $regex;
        $messages = [];

        foreach ((new Detector())->find($regex, $this->reDoSSeconds) as $vulnerability) {
            $messages[] = self::vulnerability($source, $vulnerability);
        }

        return $messages;
    }

    /**
     * The errors and likely mistakes, and the notes when asked for; ReDoS is not among them.
     *
     * @return list<array{string, string}> message and rule
     *
     * @throws RegularExpressionException
     */
    public function lint(RegularExpression $regex): array
    {
        if (!$this->lint) {
            return [];
        }

        $source = (string) $regex;
        $found = [];

        foreach ($this->linter->lint($regex, 0) as $finding) {
            if ($finding->severity !== Finding::INFO || $this->simplifications) {
                $found[] = [sprintf('%s: %s', $source, self::finding($finding)), $finding->rule];
            }
        }

        return $found;
    }

    /**
     * A preg_*() call: whether its patterns compile, the linter, ReDoS, the references in its replacements.
     *
     * @return list<array{string, string}> message and kind: "invalid", "redos", "replacement" or the linter's rule
     */
    public function preg(FuncCall $call, Values $values): array
    {
        $found = [];

        foreach (PregCalls::patterns($call, $values) as $pattern) {
            $found = [...$found, ...$this->checked["preg\0" . $pattern] ??= $this->checkPreg($pattern)];
        }

        if ($this->lint && !in_array('replacement', $this->without, true)) {
            foreach (PregCalls::replacements($call, $values) as $message) {
                $found[] = [$message, 'replacement'];
            }
        }

        return $found;
    }

    /**
     * A pattern a framework keeps: whether it compiles, the linter, ReDoS.
     *
     * @return list<array{string, string}> message, with where the pattern is, and kind
     */
    public function framework(FrameworkPattern $pattern): array
    {
        $key = ($pattern->fragment ? 'f' : 'p') . ($pattern->note === null ? '' : 'n') . $pattern->where . "\0" . $pattern->source;

        return $this->checked[$key] ??= $this->checkFramework($pattern);
    }

    /**
     * @return list<array{string, string}>
     */
    private function checkPreg(string $pattern): array
    {
        try {
            $regex = RegularExpression::fromPattern($pattern);

            return [...$this->lint($regex), ...array_map(static fn (string $message): array => [$message, 'redos'], $this->reDoS($regex))];
        } catch (RegularExpressionException $exception) {
            return [[$pattern . ': ' . self::invalid($exception), 'invalid']];
        }
    }

    /**
     * @return list<array{string, string}>
     */
    private function checkFramework(FrameworkPattern $pattern): array
    {
        $prefix = sprintf('%s %s: ', $pattern->where, $pattern->source);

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

            return [[$prefix . $message . '.', 'invalid']];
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

            $found[] = [$prefix . self::finding($finding), $finding->rule];
        }

        return $found;
    }
}
