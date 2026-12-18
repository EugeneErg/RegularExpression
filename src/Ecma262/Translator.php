<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

use function preg_match;
use function str_contains;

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

        $writer = new Writer($regex, $this->modifiers && $regex->isUtf());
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
