<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Diagram;

use Closure;

/**
 * A piece of a diagram: its size around the line that runs through it, and how it is drawn when the
 * line enters it at a point. The line leaves it at the same height, $width further.
 *
 * @internal
 */
final readonly class Part
{
    /**
     * @param int $up how far it reaches above the line
     * @param int $down how far below
     * @param Closure(int, int): string $draw SVG of it, entered at x, y
     */
    public function __construct(public int $width, public int $up, public int $down, public Closure $draw)
    {
    }

    public function at(int $x, int $y): string
    {
        return ($this->draw)($x, $y);
    }
}
