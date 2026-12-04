<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use Stringable;

use function is_array;
use function is_int;
use function is_string;

/**
 * One match: the whole matched text (group 0) and the groups that took part in it, by number and
 * by name.
 *
 *     $match = RegularExpression::fromPattern('/(?<year>\d{4})-(\d\d)?/')->match('on 2024-');
 *     $match->text();          // "2024-"
 *     $match->offset();        // 3
 *     $match->group('year');   // "2024"
 *     $match->group(2);        // null: the group did not take part
 */
final readonly class MatchResult implements Stringable
{
    /**
     * @param array<int|string, Capture> $captures the groups that took part, 0 being the whole match
     */
    public function __construct(public array $captures)
    {
    }

    public function __toString(): string
    {
        return $this->text();
    }

    /**
     * From what preg_* gives with PREG_OFFSET_CAPTURE and PREG_UNMATCHED_AS_NULL.
     *
     * @param array<array-key, mixed> $match
     *
     * @internal
     */
    public static function fromPreg(array $match): self
    {
        $captures = [];

        foreach ($match as $key => $value) {
            if (is_array($value) && is_string($value[0] ?? null) && is_int($value[1] ?? null)) {
                $captures[$key] = new Capture($value[0], $value[1]);
            }
        }

        return new self($captures);
    }

    /**
     * The whole matched text.
     */
    public function text(): string
    {
        return $this->captures[0]->text ?? '';
    }

    /**
     * Where the match starts in the subject, in bytes.
     */
    public function offset(): int
    {
        return $this->captures[0]->offset ?? 0;
    }

    /**
     * The text of a group, null if it did not take part in the match.
     */
    public function group(int|string $group): string|null
    {
        return $this->captures[$group]->text ?? null;
    }

    public function capture(int|string $group): Capture|null
    {
        return $this->captures[$group] ?? null;
    }

    public function has(int|string $group): bool
    {
        return isset($this->captures[$group]);
    }

    /**
     * The texts of the groups that took part, by number and by name.
     *
     * @return array<int|string, string>
     */
    public function groups(): array
    {
        return array_map(static fn (Capture $capture): string => $capture->text, $this->captures);
    }
}
