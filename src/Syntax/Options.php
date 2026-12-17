<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use function str_contains;
use function str_replace;
use function str_split;

/**
 * The options in effect as a walk goes through a pattern, as PCRE2 sets them: the modifiers first;
 * (?i) for the rest of its group, later branches too; (?i:…) for the group; (?^) unsets i, m, n, s
 * and x.
 *
 * @internal
 */
final class Options
{
    private const RESET = 'imnsx';

    public string $current;

    public function __construct(string $modifiers)
    {
        $this->current = '';

        foreach (str_split(Context::OPTIONS) as $option) {
            if (str_contains($modifiers, $option)) {
                $this->current .= $option;
            }
        }
    }

    public function change(string $on, string $off, bool $reset): void
    {
        $current = $this->current;

        if ($reset) {
            $current = str_replace(str_split(self::RESET), '', $current);
        }

        $next = '';

        foreach (str_split(Context::OPTIONS) as $option) {
            if ((str_contains($current, $option) || str_contains($on, $option)) && !str_contains($off, $option)) {
                $next .= $option;
            }
        }

        $this->current = $next;
    }
}
