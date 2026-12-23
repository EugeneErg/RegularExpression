<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\ReDoS;

/**
 * What the inputs for one repeat are made of.
 *
 * @internal
 */
final readonly class Shape
{
    /**
     * @param string $lead what leads to the repeat
     * @param string|null $away the same, and a character of the repeat's own
     * @param string|null $met the same, and the character a match must end with
     * @param list<string> $pumps the pieces to repeat, the likeliest first
     * @param list<string> $endings the likeliest first
     */
    public function __construct(
        public string $lead,
        public string|null $away,
        public string|null $met,
        public array $pumps,
        public array $endings,
    ) {
    }
}
