<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use ArgumentCountError;
use Closure;

use function count;
use function is_array;
use function is_int;

use const PREG_OFFSET_CAPTURE;
use const PREG_UNMATCHED_AS_NULL;

readonly class RegularExpressions
{
    /**
     * @var RegularExpression[]
     */
    public array $items;

    public function __construct(RegularExpression ...$regularExpressions)
    {
        $this->items = $regularExpressions;
    }

    public function replace(
        string $subject,
        string|Strings $replacement,
        int|null $limit = null,
        bool $filter = false,
    ): ResultCount {
        /** @var string $result */
        [$result, $count] = $this->replaceSome($subject, $replacement, $limit, $filter);

        return new ResultCount($count, $result);
    }

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string|Callables $replacement
     *                                                                                         one callback, or one per pattern
     */
    public function replaceCallback(
        string $subject,
        callable|Callables $replacement,
        int|null $limit = null,
        bool $offsetCapture = false,
    ): ResultCount {
        /** @var string $result */
        [$result, $count] = $this->replaceSomeCallback($subject, $replacement, $limit, $offsetCapture);

        return new ResultCount($count, $result);
    }

    public function multiReplace(
        Strings $subject,
        string|Strings $replacement,
        int|null $limit = null,
        bool $filter = false,
    ): ResultsCount {
        /** @var string[] $result */
        [$result, $count] = $this->replaceSome($subject, $replacement, $limit, $filter);

        return new ResultsCount($count, new Strings(...$result));
    }

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string|Callables $replacement
     */
    public function multiReplaceCallback(
        Strings $subject,
        callable|Callables $replacement,
        int|null $limit = null,
        bool $offsetCapture = false,
    ): ResultsCount {
        /** @var string[] $result */
        [$result, $count] = $this->replaceSomeCallback($subject, $replacement, $limit, $offsetCapture);

        return new ResultsCount($count, new Strings(...$result));
    }

    /**
     * @return array{0: string|string[], 1: int}
     */
    private function replaceSome(
        string|Strings $subject,
        string|Strings $replacement,
        int|null $limit,
        bool $filter,
    ): array {
        $result = $filter
            ? preg_filter(
                array_map(static fn (RegularExpression $value): string => (string) $value, $this->items),
                $replacement instanceof Strings ? $replacement->items : $replacement,
                $subject instanceof Strings ? $subject->items : $subject,
                $limit ?? -1,
                $count,
            )
            : preg_replace(
                array_map(static fn (RegularExpression $value): string => (string) $value, $this->items),
                $replacement instanceof Strings ? $replacement->items : $replacement,
                $subject instanceof Strings ? $subject->items : $subject,
                $limit ?? -1,
                $count,
            );

        /** @var string|string[] $result */
        return [$result, $count];
    }

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string|Callables $replacement
     *
     * @return array{0: string|string[], 1: int}
     */
    private function replaceSomeCallback(
        string|Strings $subject,
        callable|Callables $replacement,
        int|null $limit,
        bool $offsetCapture,
    ): array {
        $count = 0;

        if ($replacement instanceof Callables) {
            if (count($replacement->items) !== count($this->items)) {
                throw new ArgumentCountError('The number of elements in replacement does not match the number of patterns.', 0);
            }

            $patterns = [];

            foreach (array_values($this->items) as $index => $regularExpression) {
                $patterns[(string) $regularExpression] = $this->callback($replacement->items[$index], $offsetCapture);
            }

            $result = preg_replace_callback_array(
                $patterns,
                $subject instanceof Strings ? $subject->items : $subject,
                $limit ?? -1,
                $count,
                PREG_UNMATCHED_AS_NULL|($offsetCapture ? PREG_OFFSET_CAPTURE : 0),
            );
        } else {
            $result = preg_replace_callback(
                array_map(static fn (RegularExpression $value): string => (string) $value, $this->items),
                $this->callback($replacement, $offsetCapture),
                $subject instanceof Strings ? $subject->items : $subject,
                $limit ?? -1,
                $count,
                PREG_UNMATCHED_AS_NULL|($offsetCapture ? PREG_OFFSET_CAPTURE : 0),
            );
        }

        // the count preg_replace_callback_array() gives by reference is not typed
        return [$result ?? throw new RegularExpressionException(), is_int($count) ? $count : 0];
    }

    /**
     * @param callable(array<int|string, OffsetCapture|string>): string $replacement
     *
     * @return Closure(array<int|string, mixed>): string
     */
    private function callback(callable $replacement, bool $offsetCapture): Closure
    {
        return $offsetCapture
            ? fn (array $match): string => $replacement($this->prepareMatchOffsetCapture($match))
            : fn (array $match): string => $replacement($this->prepareMatch($match));
    }

    /**
     * @param array<int|string, mixed> $match
     *
     * @return array<int|string, string>
     */
    private function prepareMatch(array $match): array
    {
        return array_filter($match, is_string(...));
    }

    /**
     * @param array<int|string, mixed> $match
     *
     * @return array<int|string, OffsetCapture>
     */
    private function prepareMatchOffsetCapture(array $match): array
    {
        $result = [];

        foreach ($match as $key => $value) {
            if (is_array($value) && \is_string($value[0] ?? null) && is_int($value[1] ?? null)) {
                $result[$key] = new OffsetCapture($value[0], $value[1]);
            }
        }

        return $result;
    }
}
