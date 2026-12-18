<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

/**
 * A PCRE pattern written in ECMA-262: it matches the same strings, as preg_match() and
 * RegExp.prototype.test() search, with the u flag.
 */
final readonly class Translation
{
    /**
     * @param string $pattern the ECMA-262 source, without delimiters, for new RegExp($pattern, 'u')
     * @param bool $unicodeOnly the pattern is right only with the u flag: \p{…}, \u{…}, a character
     *                          beyond U+FFFF, or a class that takes one
     * @param bool $needsLookbehind the pattern uses (?<=…) or (?<!…), which Safari before 16.4 lacks
     * @param bool $assumedUtf8 the PCRE pattern has no u and was read as if it had (assumeUtf8: true)
     */
    public function __construct(
        public string $pattern,
        public bool $unicodeOnly,
        public bool $needsLookbehind,
        public bool $assumedUtf8 = false,
    ) {
    }
}
