<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use EugeneErg\RegularExpression\InvalidPatternException;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function mb_str_split;
use function mb_strlen;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_split;
use function substr;
use function usort;

/**
 * PCRE patterns written in ECMA-262 (JavaScript, JSON Schema "pattern"), matching the same strings:
 *
 *     (new Translator())->fromPcre(RegularExpression::fromPattern('/^\d+$/'))->pattern;   // ^\p{Nd}+(?=\n?$)
 *
 * What a construct takes is asked of PCRE itself, so \d with u is \p{Nd}, \s is the characters PCRE
 * counts as space, and i is written out as the cases PCRE matches: the translation needs no flag
 * but u. What has no equivalent is refused, all of it at once.
 */
final readonly class Translator
{
    private const FLAGS = 'dgimsuvy';

    /**
     * @param bool $modifiers use ES2025 (?i:…) groups for letters under i instead of writing their cases out
     * @param bool $assumeUtf8 translate a pattern without u as if it had u, instead of refusing what reads bytes
     */
    public function __construct(
        private bool $modifiers = false,
        private bool $assumeUtf8 = false,
    ) {
    }

    /**
     * An ECMA-262 pattern, as RegExp takes it with its flags, written in PCRE with the same matches:
     *
     *     (new Translator())->toPcre('^\\d+$');   // /^[0-9]+$/Du
     *
     * \d, \w, \s, \b and . are written as ECMA-262 has them (PHP's u would make \d Unicode), i as the
     * cases ECMA-262 matches, and a backreference to a group not set matches nothing, as in ECMA-262.
     *
     * @param string $flags RegExp's flags: i, m, s, u, v and y change what matches; d and g do not
     *
     * @throws InvalidPatternException the pattern or the flags are not ECMA-262
     * @throws UntranslatableException
     */
    public function toPcre(string $pattern, string $flags = 'u'): RegularExpression
    {
        foreach (str_split($flags) as $index => $flag) {
            if (!str_contains(self::FLAGS, $flag) || str_contains(substr($flags, 0, $index), $flag)) {
                throw new InvalidPatternException(sprintf('Invalid ECMA-262 flags %s: %s.', $flags, str_contains(self::FLAGS, $flag) ? $flag . ' twice' : 'no flag ' . $flag), 0);
            }
        }

        if (str_contains($flags, 'u') && str_contains($flags, 'v')) {
            throw new InvalidPatternException(sprintf('Invalid ECMA-262 flags %s: u and v together.', $flags), 0);
        }

        $reader = new Reader($pattern, $flags);
        $root = $reader->read(str_contains($flags, 'i'), str_contains($flags, 'm'), str_contains($flags, 's'));
        $writer = new PcreWriter($reader->names, str_contains($flags, 'u') || str_contains($flags, 'v'), mb_str_split($pattern, 1, 'UTF-8'));
        $pcre = $writer->write($root);
        $issues = [...$reader->issues, ...$writer->issues];

        if ($issues !== []) {
            usort($issues, static fn (Issue $a, Issue $b): int => $a->offset <=> $b->offset);

            throw new UntranslatableException('/' . $pattern . '/' . $flags, $issues, 'PCRE');
        }

        try {
            // y anchors the match where the search starts, as A does
            return new RegularExpression($pcre, 'Du' . (str_contains($flags, 'y') ? 'A' : ''));
        } catch (InvalidPatternException $exception) {
            throw new UntranslatableException('/' . $pattern . '/' . $flags, [new Issue(
                0,
                mb_strlen($pattern, 'UTF-8'),
                $pattern,
                IssueKind::Limit,
                'PCRE does not compile it: ' . preg_replace('{^preg_match\\(\\): Compilation failed: | at offset \\d+$}', '', $exception->getMessage()),
            )], 'PCRE');
        }
    }

    /**
     * @throws UntranslatableException
     */
    public function fromPcre(RegularExpression $regex): Translation
    {
        $assumed = false;

        if ($this->assumeUtf8 && !$regex->isUtf() && preg_match('//u', $regex->pattern) === 1) {
            try {
                $regex = $regex->withModifiers($regex->modifiers . 'u');
                $assumed = true;
            } catch (RegularExpressionException) {
                // a pattern that does not compile with u is read as bytes
            }
        }

        $writer = new EcmaWriter($regex, $this->modifiers && $regex->isUtf());
        $pattern = $writer->write();

        if ($writer->issues !== []) {
            throw new UntranslatableException((string) $regex, $writer->issues);
        }

        return new Translation(
            $pattern,
            $writer->unicodeOnly || str_contains($pattern, '\\p{') || str_contains($pattern, '\\P{') || str_contains($pattern, '\\u{'),
            $writer->needsLookbehind,
            $assumed,
        );
    }
}
