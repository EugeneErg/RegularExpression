<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Lsp;

use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\Format\Formatter;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Optimize\Optimization;
use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use InvalidArgumentException;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function in_array;
use function strlen;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * What the editor shows of the patterns of a file: findings, a pattern in words, fixes.
 *
 * @internal
 *
 * @phpstan-type Range array{start: array{line: int, character: int}, end: array{line: int, character: int}}
 * @phpstan-type Diagnostic array{range: Range, severity: int, source: string, code: string, message: string}
 */
final class Adviser
{
    private const ERROR = 1;

    private const WARNING = 2;

    private const HINT = 4;

    /**
     * the shortest pattern worth more than a line.
     */
    private const LONG = 40;

    /**
     * the route around a part of its pattern is not the part's: its modifiers and anchors.
     */
    private const NOT_FOR_FRAGMENTS = ['modifier.unused', 'anchor.dollarNewline'];

    /**
     * @var array<string, list<Finding>> by pattern: an edit elsewhere in the file changes none
     */
    private array $findings = [];

    /**
     * @var array<string, Optimization> by pattern: editors ask at every move of the cursor
     */
    private array $shorter = [];

    private readonly Linter $linter;

    /**
     * @param bool $notes show what can be written plainer too, as hints
     * @param float $reDoSSeconds for each pattern; 0 leaves the search out
     * @param list<string> $without the codes not shown
     * @param string|null $php the versions the project runs on: ">=8.1"
     */
    public function __construct(private readonly bool $notes = true, private readonly float $reDoSSeconds = 0.3, array $without = [], string|null $php = null)
    {
        $linter = Linter::default()->without(...$without);

        try {
            $this->linter = $php === null ? $linter : $linter->forPhp(PhpRange::of($php));
        } catch (InvalidArgumentException) {
            // a mistyped setting does not take the editor's checks away
            $this->linter = $linter;
        }
    }

    /**
     * @param array{int, int} $place
     * @param list<Diagnostic> $diagnostics
     *
     * @return array<string, mixed>
     */
    private static function action(Document $document, string $title, string $kind, array $place, string $text, array $diagnostics = []): array
    {
        $action = [
            'title' => $title,
            'kind' => $kind,
            'edit' => ['changes' => [$document->uri => [['range' => $document->text->range(...$place), 'newText' => $text]]]],
        ];

        return $diagnostics === [] ? $action : [...$action, 'diagnostics' => $diagnostics];
    }

    /**
     * @return list<string> as code, what cannot be seen escaped
     */
    private static function strings(RegularExpression $regex, bool $matching): array
    {
        $generator = new StringGenerator(attempts: 20, randomizer: new Randomizer(new Mt19937(1)), maxLength: 60);
        $strings = [];

        for ($i = 0; $i < ($matching ? 3 : 2); ++$i) {
            try {
                $string = $matching ? $generator->generate($regex) : $generator->generateNonMatching($regex);
            } catch (RegularExpressionException) {
                break;
            }

            $strings[] = '`` ' . json_encode($string, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR) . ' ``';
        }

        return array_values(array_unique($strings));
    }

    /**
     * PCRE tells the place after what is wrong; in these errors its older releases tell the place of it.
     */
    private static function pointsAtTheCharacter(string $message): bool
    {
        static $older = null;

        if ($older === null) {
            // broken to see how it fails: @regex-ignore
            @preg_match('/)/', ''); // @phpstan-ignore regexp.pattern
            $older = str_ends_with(error_get_last()['message'] ?? '', ' at offset 0');
            error_clear_last();
        }

        return $older && preg_match('{^Compilation failed: (?:unmatched closing|quantifier does not|range out of order|unrecognized character after \\(\\?)}', $message) === 1;
    }

    /**
     * @return list<Diagnostic>
     */
    public function diagnostics(Document $document): array
    {
        $found = [];

        foreach ($document->patterns as $pattern) {
            if ($pattern->regex instanceof RegularExpressionException) {
                $found[] = $this->invalid($document, $pattern, $pattern->regex);

                continue;
            }

            foreach ($this->findings($pattern) as $finding) {
                $message = $finding->message . ($finding->fix === null || $finding->fix === '' ? '' : '; write ' . $finding->fix);
                $found[] = $this->diagnostic($document, $this->place($pattern, $finding), match ($finding->severity) {
                    Finding::ERROR => self::ERROR,
                    Finding::WARNING => self::WARNING,
                    default => self::HINT,
                }, $finding->rule, $message);
            }
        }

        foreach ($document->replacements as [$from, $to, $message]) {
            $found[] = $this->diagnostic($document, [$from, $to], self::WARNING, 'replacement', $message);
        }

        return $found;
    }

    /**
     * The pattern in words, with strings it matches and one it does not.
     *
     * @return array{contents: array{kind: string, value: string}, range: Range}|null
     */
    public function hover(Document $document, int $offset): array|null
    {
        $pattern = $document->at($offset);

        if (!$pattern?->regex instanceof RegularExpression) {
            return null;
        }

        $regex = $pattern->regex;
        $lines = ["```\n" . $regex . "\n```", (new Explainer())->explain($regex)];
        $matching = self::strings($regex, true);
        $missing = self::strings($regex, false);

        if ($matching !== []) {
            $lines[] = '**Matches**  ' . implode('  ', $matching);
        }

        if ($missing !== []) {
            $lines[] = '**Does not**  ' . implode('  ', $missing);
        }

        return [
            'contents' => ['kind' => 'markdown', 'value' => implode("\n\n", $lines)],
            'range' => $document->text->range($pattern->from, $pattern->to),
        ];
    }

    /**
     * The fixes of the findings in a range, and the pattern written shorter.
     *
     * @return list<array<string, mixed>>
     */
    public function actions(Document $document, int $from, int $to): array
    {
        $actions = [];

        foreach ($document->patterns as $pattern) {
            if ($pattern->regex instanceof RegularExpressionException || $pattern->literal === null || $pattern->to < $from || $pattern->from > $to) {
                continue;
            }

            foreach ($this->findings($pattern) as $finding) {
                $place = $this->place($pattern, $finding);
                $edit = $place[1] < $from || $place[0] > $to ? null : $this->fix($pattern, $finding);

                if ($edit !== null) {
                    $actions[] = self::action($document, $finding->fix === '' ? 'Remove ' . $finding->part : 'Replace ' . $finding->part . ' with ' . $finding->fix, 'quickfix', $place, $edit, [
                        $this->diagnostic($document, $place, self::WARNING, $finding->rule, $finding->message),
                    ]);
                }
            }

            $shorter = $pattern->whole ? $this->shorter[(string) $pattern->regex] ??= Optimizer::default()->optimize($pattern->regex) : null;

            if ($shorter !== null && $shorter->changed()) {
                $edit = $pattern->literal->write(0, strlen($pattern->literal->value), (string) $shorter->optimized);

                if ($edit !== null) {
                    $actions[] = self::action(
                        $document,
                        ($shorter->proven ? 'Simplify, proven to match the same: ' : 'Simplify: ') . $shorter->optimized,
                        'refactor.rewrite',
                        $pattern->literal->place(0, strlen($pattern->literal->value)),
                        $edit,
                    );
                }
            }

            $actions = [...$actions, ...$pattern->whole ? $this->layouts($document, $pattern, $pattern->literal, $pattern->regex) : []];
        }

        return $actions;
    }

    /**
     * A pattern long enough, over lines, indented as the code is.
     *
     * @return list<array<string, mixed>>
     */
    private function layouts(Document $document, Occurrence $pattern, Literal $literal, RegularExpression $regex): array
    {
        if (strlen($regex->pattern) < self::LONG && !str_contains($regex->pattern, "\n")) {
            return [];
        }

        $line = strrchr("\n" . substr($document->text->source, 0, $pattern->from), "\n");
        $margin = $line === false ? 0 : strspn($line, ' ', 1);
        $actions = [];

        foreach (['Lay the pattern out over lines' => false, 'Lay the pattern out over lines, with comments' => true] as $title => $comments) {
            $formatted = (new Formatter(comments: $comments, margin: $margin))->format($regex);
            $edit = (string) $formatted === (string) $regex ? null : $literal->write(0, strlen($literal->value), (string) $formatted, true);

            if ($edit !== null) {
                $actions[] = self::action($document, $title, 'refactor.rewrite', $literal->place(0, strlen($literal->value)), $edit);
            }
        }

        return $actions;
    }

    /**
     * What to write in the file in place of the finding's part, when what comes of it compiles.
     */
    private function fix(Occurrence $pattern, Finding $finding): string|null
    {
        if ($finding->fix === null || $finding->offset === null || $finding->length === null || $pattern->literal === null || !$pattern->regex instanceof RegularExpression) {
            return null;
        }

        $start = $pattern->bytes($finding->offset);
        $length = $pattern->bytes($finding->offset + $finding->length) - $start;

        try {
            new RegularExpression(substr_replace($pattern->source, $finding->fix, $start, $length), $pattern->regex->modifiers, $pattern->regex->openDelimiter);
        } catch (RegularExpressionException) {
            return null;
        }

        return $pattern->literal->write($pattern->start + $start, $length, $finding->fix);
    }

    /**
     * @return list<Finding>
     */
    private function findings(Occurrence $pattern): array
    {
        if (!$pattern->regex instanceof RegularExpression) {
            return [];
        }

        $regex = $pattern->regex;
        $this->findings[(string) $regex] ??= $this->linter->lint($regex, $this->reDoSSeconds);

        return array_values(array_filter(
            $this->findings[(string) $regex],
            fn (Finding $finding): bool => ($this->notes || $finding->severity !== Finding::INFO)
                && !($pattern->fragment && in_array($finding->rule, self::NOT_FOR_FRAGMENTS, true)),
        ));
    }

    /**
     * @return array{int, int}
     */
    private function place(Occurrence $pattern, Finding $finding): array
    {
        if ($finding->offset === null || $finding->length === null) {
            return $pattern->place(null, null);
        }

        $start = $pattern->bytes($finding->offset);

        return $pattern->place($start, $pattern->bytes($finding->offset + $finding->length) - $start);
    }

    /**
     * @return Diagnostic
     */
    private function invalid(Document $document, Occurrence $pattern, RegularExpressionException $exception): array
    {
        $message = (string) preg_replace('{^preg_match\\(\\): }', '', $exception->getMessage());
        $place = $pattern->place(null, null);

        // PCRE counts from after the delimiter; the source of a pattern that does not compile has it
        if ($pattern->literal !== null && !$pattern->fragment && preg_match('{ at offset (\\d+)$}D', $message, $at) === 1) {
            $offset = $pattern->start + (int) $at[1] + (preg_match('{^\\s*[^\\w\\s\\\\]}', $pattern->source) === 1 ? 1 : 0);
            $place = $pattern->literal->place(max(0, $offset - (self::pointsAtTheCharacter($message) ? 0 : 1)), 1);
        }

        return $this->diagnostic($document, $place, self::ERROR, 'invalid', $pattern->note ?? $message);
    }

    /**
     * @param array{int, int} $place
     *
     * @return Diagnostic
     */
    private function diagnostic(Document $document, array $place, int $severity, string $code, string $message): array
    {
        return [
            'range' => $document->text->range(...$place),
            'severity' => $severity,
            'source' => 'regex',
            'code' => $code,
            'message' => $message,
        ];
    }
}
