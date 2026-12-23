<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use function str_contains;

/**
 * The modifiers a part of the pattern is under, of those that change what it matches.
 *
 * @internal
 */
final readonly class Flags
{
    /**
     * as modifiers of a regex: "ui".
     */
    public string $text;

    private function __construct(public bool $utf, public bool $caseless, public bool $dotAll, public bool $multiline)
    {
        $this->text = ($utf ? 'u' : '') . ($caseless ? 'i' : '') . ($dotAll ? 's' : '') . ($multiline ? 'm' : '');
    }

    public static function of(string $modifiers, bool $utf): self
    {
        return new self($utf, str_contains($modifiers, 'i'), str_contains($modifiers, 's'), str_contains($modifiers, 'm'));
    }

    /**
     * After (?i-s) or (?^i).
     */
    public function changed(string $on, string $off, bool $reset): self
    {
        if ($on === '' && $off === '' && !$reset) {
            return $this;
        }

        return new self(
            $this->utf,
            (str_contains($on, 'i') || ($this->caseless && !$reset)) && !str_contains($off, 'i'),
            (str_contains($on, 's') || ($this->dotAll && !$reset)) && !str_contains($off, 's'),
            (str_contains($on, 'm') || ($this->multiline && !$reset)) && !str_contains($off, 'm'),
        );
    }
}
