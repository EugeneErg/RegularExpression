<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use Random\Randomizer;

use function count;

/**
 * Strings changed a little, so that they miss a pattern only just, and strings of random characters.
 *
 * @internal
 */
final readonly class NearMisses
{
    public function __construct(private Randomizer $randomizer)
    {
    }

    /**
     * One small change, sometimes two or three: a character taken out, put in, changed, or two swapped; then the
     * length brought within the bounds.
     *
     * @param list<string> $characters
     *
     * @return list<string>
     */
    public function changed(array $characters, Plan $plan, int $lowest, int $highest): array
    {
        // mostly one change: the string misses the pattern only just
        $roll = $this->randomizer->getInt(0, 9);

        for ($i = $roll < 6 ? 1 : ($roll < 9 ? 2 : 3); $i > 0; --$i) {
            $count = count($characters);
            $at = $this->randomizer->getInt(0, $count);
            $kind = $count === 0 ? 1 : $this->randomizer->getInt(0, 3);

            if ($kind === 0 || $kind === 2 || $kind === 3) {
                $at = min($at, $count - 1);
            }

            match ($kind) {
                0 => array_splice($characters, $at, 1),
                1 => array_splice($characters, $at, 0, [$this->randomCharacter($plan)]),
                2 => $characters[$at] = $this->randomCharacter($plan),
                default => $at + 1 < $count
                    ? [$characters[$at], $characters[$at + 1]] = [$characters[$at + 1], $characters[$at]]
                    : $characters[$at] = $this->randomCharacter($plan),
            };
        }

        while (count($characters) > $highest) {
            array_splice($characters, $this->randomizer->getInt(0, count($characters) - 1), 1);
        }

        while (count($characters) < $lowest) {
            array_splice($characters, $this->randomizer->getInt(0, count($characters)), 0, [$this->randomCharacter($plan)]);
        }

        return array_values($characters);
    }

    /**
     * @return list<string>
     */
    public function random(Plan $plan, int $length): array
    {
        $result = [];

        for ($i = 0; $i < $length; ++$i) {
            $result[] = $this->randomCharacter($plan);
        }

        return $result;
    }

    /**
     * A character written in the pattern, a printable ASCII or white space one, in UTF mode now and
     * then one beyond ASCII. Without UTF mode no byte beyond ASCII is made up: the string stays valid
     * UTF-8 if the pattern is.
     */
    private function randomCharacter(Plan $plan): string
    {
        $kind = $this->randomizer->getInt(0, 9);

        if ($kind < 3 && $plan->alphabet !== []) {
            return $plan->alphabet[$this->randomizer->getInt(0, count($plan->alphabet) - 1)];
        }

        if ($kind === 9 && $plan->utf) {
            $more = Characters::more($plan->utf)[0];

            return $more[$this->randomizer->getInt(0, count($more) - 1)];
        }

        $basic = Characters::basic();

        return $basic[$this->randomizer->getInt(0, count($basic) - 1)];
    }
}
