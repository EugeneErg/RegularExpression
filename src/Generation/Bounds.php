<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\RegularExpressionException;

/**
 * The lengths a string may have, in characters; null for no bound.
 *
 * @internal
 */
final readonly class Bounds
{
    /**
     * @throws RegularExpressionException
     */
    public function __construct(public int|null $min, public int|null $max)
    {
        if (($min ?? 0) < 0 || ($max ?? 0) < 0) {
            throw new RegularExpressionException('A length cannot be negative.', 0);
        }
    }

    public function areSet(): bool
    {
        return $this->min !== null || $this->max !== null;
    }

    public function fit(int $length): bool
    {
        return $length >= ($this->min ?? 0) && ($this->max === null || $length <= $this->max);
    }

    /**
     * For a message: " of length 3 to 8", or nothing.
     */
    public function described(): string
    {
        return match (true) {
            $this->min === null && $this->max === null => '',
            $this->min === $this->max => ' of length ' . $this->min,
            $this->max === null => ' of length ' . $this->min . ' or more',
            $this->min === null => ' of length ' . $this->max . ' or less',
            default => ' of length ' . $this->min . ' to ' . $this->max,
        };
    }
}
