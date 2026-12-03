<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

/**
 * One replacement callback per pattern of RegularExpressions.
 */
readonly class Callables
{
    /**
     * @var list<callable(array<int|string, OffsetCapture|string>): string>
     */
    public array $items;

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string ...$callables
     */
    public function __construct(callable ...$callables)
    {
        $this->items = array_values($callables);
    }
}
