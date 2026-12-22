<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Transpile;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\IssueKind;
use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function array_map;
use function in_array;
use function max;
use function preg_match;
use function str_contains;
use function str_replace;
use function strlen;

/**
 * A PCRE pattern written for another language, matching the same strings:
 *
 *     $python = (new Transpiler())->transpile(RegularExpression::fromPattern('/^\w++$/D'), Dialect::Python);
 *     $python->code;   // re.compile(r'^(?>[0-9A-Z_a-z]+)\Z')
 *
 * What the languages read otherwise is written out. What a language does not have is refused, all of
 * it at once; an atomic group or a possessive repeat for Go and Rust, which have none, only unless
 * the pattern is proven to match the same without it.
 */
final readonly class Transpiler
{
    /**
     * the repeats from which Rust's limit of 10 MB may be reached.
     */
    private const LARGE_REPEAT = 200;

    private const CHARACTERS = '(*UTF)';

    /**
     * @param bool $assumeUtf8 read a pattern without u that takes parts of characters, as . does, as taking
     *                         characters, \d, \w and \s ASCII as they are; false: refuse it
     */
    public function __construct(private bool $assumeUtf8 = true, private Comparer $comparer = new Comparer())
    {
    }

    private static function name(Dialect $dialect): string
    {
        return match ($dialect) {
            Dialect::JavaScript => 'JavaScript',
            Dialect::Python => 'Python',
            Dialect::Go => 'Go',
            Dialect::Rust => 'Rust',
        };
    }

    /**
     * The pattern as the source of the language, ready to paste.
     */
    private static function code(string $pattern, Dialect $dialect): string
    {
        switch ($dialect) {
            case Dialect::JavaScript:
                return '/' . ($pattern === '' ? '(?:)' : $pattern) . '/u';

            case Dialect::Python:
                if (!str_contains($pattern, '\'')) {
                    return 're.compile(r\'' . $pattern . '\')';
                }

                return 're.compile(r"' . str_replace('"', '\\x22', $pattern) . '")';

            case Dialect::Go:
                return 'regexp.MustCompile(`' . str_replace('`', '\\x60', $pattern) . '`)';

            case Dialect::Rust:
                $marks = '';

                while (str_contains($pattern, '"' . $marks)) {
                    $marks .= '#';
                }

                return 'Regex::new(r' . $marks . '"' . $pattern . '"' . $marks . ').unwrap()';
        }
    }

    /**
     * @throws UntranslatableException
     */
    public function transpile(RegularExpression $regex, Dialect $dialect): Transpilation
    {
        try {
            return $this->write($regex, $regex, $dialect, false);
        } catch (UntranslatableException $exception) {
            $characters = $this->assumeUtf8 && !$regex->isUtf() ? $this->ofCharacters($regex, $exception->issues) : null;

            if ($characters === null) {
                throw $exception;
            }
        }

        try {
            return $this->write($regex, $characters, $dialect, true);
        } catch (UntranslatableException $exception) {
            $prefix = strlen(self::CHARACTERS);

            throw new UntranslatableException((string) $regex, array_map(static fn (Issue $issue): Issue => new Issue(
                max(0, $issue->offset - $prefix),
                $issue->length,
                $issue->construct,
                $issue->kind,
                $issue->reason,
            ), $exception->issues), self::name($dialect));
        }
    }

    /**
     * The pattern read as one of characters, if that is what stands in the way.
     *
     * @param list<Issue> $issues
     */
    private function ofCharacters(RegularExpression $regex, array $issues): RegularExpression|null
    {
        foreach ($issues as $issue) {
            if (in_array($issue->kind, [IssueKind::Bytes, IssueKind::ByteSemantics], true) && preg_match('//u', $regex->pattern) === 1) {
                try {
                    return new RegularExpression(self::CHARACTERS . $regex->pattern, $regex->modifiers);
                } catch (RegularExpressionException) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @throws UntranslatableException
     */
    private function write(RegularExpression $original, RegularExpression $regex, Dialect $dialect, bool $assumed): Transpilation
    {
        $notes = $assumed ? ['The pattern has no u, so PHP reads bytes; this one reads characters, as . in it was meant to.'] : [];

        if ($dialect === Dialect::JavaScript) {
            $pattern = (new Translator())->fromPcre($regex)->pattern;

            return new Transpilation($dialect, $pattern, self::code($pattern, $dialect), $assumed, $notes);
        }

        $writer = $dialect === Dialect::Python ? new PythonWriter($regex) : new LinearWriter($regex, $dialect);
        $pattern = $writer->write();

        if ($writer->issues === [] && $writer instanceof LinearWriter && $writer->relaxed !== [] && !$this->proven($regex)) {
            $writer->issues = $writer->relaxed;
        }

        if ($writer->issues !== []) {
            throw new UntranslatableException((string) $original, $writer->issues, self::name($dialect));
        }

        if ($writer instanceof PythonWriter) {
            $notes[] = 'Find with search(): match() looks at the start of the string only.';

            if ($writer->atomic) {
                $notes[] = 'Python 3.11 or later: it has an atomic group or a possessive repeat.';
            }
        } else {
            if ($writer->takesLineBreak) {
                $notes[] = '$ lets a final line break through, and here the match takes it: write \\z, or $ with D, if it should not.';
            }

            if ($dialect === Dialect::Rust && $writer->most > self::LARGE_REPEAT) {
                $notes[] = 'With repeats this long it may be larger than Regex::new() takes: RegexBuilder::size_limit() raises the limit.';
            }
        }

        return new Transpilation($dialect, $pattern, self::code($pattern, $dialect), $assumed, $notes);
    }

    /**
     * Whether the pattern as Go and Rust read it gives the same matches, for every subject.
     */
    private function proven(RegularExpression $regex): bool
    {
        $model = (new LinearWriter($regex, null))->write();
        $modifiers = str_contains($regex->modifiers, 'u') ? 'Du' : 'D';

        try {
            $read = new RegularExpression(($modifiers === 'D' && $regex->isUtf() ? self::CHARACTERS : '') . $model, $modifiers);
        } catch (RegularExpressionException) {
            return false;
        }

        return $this->comparer->same($regex, $read)->holds === true;
    }
}
