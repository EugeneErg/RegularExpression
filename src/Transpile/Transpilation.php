<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Transpile;

/**
 * A PCRE pattern written for another language: it finds a match in the same strings, at the same place
 * and with the same groups, but for what the notes say.
 */
final readonly class Transpilation
{
    /**
     * @param string $pattern the pattern in the language's syntax, as its engine takes it
     * @param string $code the expression that compiles it, as re.compile(r'…')
     * @param bool $assumedUtf8 the pattern has no u, and reads the bytes of a character one by one: it was
     *                          written to read characters, as the language does
     * @param list<string> $notes what to know before using it, for people: may be reworded in any release
     */
    public function __construct(
        public Dialect $dialect,
        public string $pattern,
        public string $code,
        public bool $assumedUtf8 = false,
        public array $notes = [],
    ) {
    }
}
