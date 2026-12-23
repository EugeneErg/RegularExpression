<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use EugeneErg\RegularExpression\Syntax\Lengths;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use Random\Randomizer;

use function intdiv;
use function max;
use function min;

use const PHP_INT_MAX;

/**
 * How a length aimed at is shared out: among the parts of a sequence and the repeats of a quantifier.
 *
 * @internal
 */
final readonly class Shares
{
    public function __construct(private Randomizer $randomizer, private int $maxRepetition)
    {
    }

    /**
     * $count × $length, no more than Lengths::IMPOSSIBLE: a length that cannot be is never multiplied
     * into a float.
     */
    public static function multiplied(int $count, int $length): int
    {
        return $length > 0 && $count > intdiv(Lengths::IMPOSSIBLE, $length) ? Lengths::IMPOSSIBLE : $count * $length;
    }

    /**
     * A length for one part among others: within what the part can have, leaving the rest what
     * they need. Out of reach, the nearest.
     *
     * @param int|null $max null for no limit
     * @param int|null $restMax null for no limit
     */
    public function part(int $aim, int $min, int|null $max, int $restMin, int|null $restMax): int
    {
        $low = max($min, $restMax === null ? $min : $aim - $restMax);
        $high = min($max ?? PHP_INT_MAX, $aim - $restMin);

        if ($low > $high) {
            return max($min, min($max ?? PHP_INT_MAX, $aim - $restMin));
        }

        return $this->randomizer->getInt($low, $high);
    }

    /**
     * A repeat count with which the repeats can add up to the length; out of reach, the nearest.
     */
    public function times(Quantified $quantified, int $aim, int $min, int|null $max): int
    {
        $low = max($quantified->min, $max === null ? ($aim > 0 ? 1 : 0) : intdiv($aim + $max - 1, $max));
        $high = $min > 0 ? intdiv($aim, $min) : $low + $this->maxRepetition;
        $high = min($high, $quantified->max ?? PHP_INT_MAX);

        if ($low <= $high) {
            return $this->randomizer->getInt($low, $high);
        }

        return max($quantified->min, min($quantified->max ?? PHP_INT_MAX, $low));
    }
}
