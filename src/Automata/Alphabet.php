<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

use EugeneErg\RegularExpression\Ecma262\CodePoints;
use EugeneErg\RegularExpression\Text\Utf8;
use LogicException;

use function chr;
use function count;
use function ord;

use const SORT_REGULAR;

/**
 * The characters in as few kinds as the programs can tell apart.
 *
 * @internal
 */
final class Alphabet
{
    /**
     * letters and digits first: an example made of them is easy to read.
     */
    private const PLAIN = [[0x61, 0x7A], [0x30, 0x39], [0x41, 0x5A], [0x21, 0x2F], [0x20, 0x20], [0x3A, 0x7E], [0x430, 0x44F], [0xA1, 0x2FF], [0x370, 0x1FFF]];

    /**
     * @var list<string> a character of each kind
     */
    public array $characters = [];

    /**
     * @var list<array<int, array<int, true>>> the sets of each program a kind is in: kind → program → set
     */
    public array $sets = [];

    /**
     * @var list<bool> whether the kind is of word characters
     */
    public array $word = [];

    /**
     * the kind that is a newline.
     */
    public int $newline = 0;

    /**
     * @var list<list<array{int, int}>> the characters of each kind
     */
    private array $ranges = [];

    /**
     * @param list<Program> $programs
     *
     * @throws Unsupported
     */
    public function __construct(array $programs, private readonly bool $utf)
    {
        $max = $utf ? CodePoints::MAX : 0xFF;
        $words = array_filter($programs, static fn (Program $program): bool => array_intersect_key($program->asserts, [
            Program::BOUNDARY => true, Program::NOT_BOUNDARY => true, Program::WORD_START => true, Program::WORD_END => true,
        ]) !== []);
        $ucp = array_unique(array_map(static fn (Program $program): bool => $program->ucp, $words), SORT_REGULAR);

        if (count($ucp) > 1) {
            throw new Unsupported('\\b of Unicode words in one and of ASCII words in the other');
        }

        $all = [-1 => [0 => [[0x0A, 0x0A]], 1 => $words === [] ? [] : CodePoints::of('\\w', $utf, '', $ucp !== [false])]];

        foreach ($programs as $index => $program) {
            $all[$index] = $program->sets;
        }

        // where a set starts or ends, in order
        $changes = $utf ? [0xD800 => [], 0xE000 => []] : [];

        foreach ($all as $program => $sets) {
            foreach ($sets as $set => $ranges) {
                foreach ($ranges as [$first, $last]) {
                    $changes[$first][] = [$program, $set, true];
                    $changes[$last + 1][] = [$program, $set, false];
                }
            }
        }

        $changes[0] ??= [];
        ksort($changes);
        $starts = array_keys($changes);
        $in = [];
        $kinds = [];

        foreach ($starts as $index => $start) {
            foreach ($changes[$start] as [$program, $set, $enters]) {
                if ($enters) {
                    $in[$program . ':' . $set] = [$program, $set];
                } else {
                    unset($in[$program . ':' . $set]);
                }
            }

            $last = min($max, ($starts[$index + 1] ?? $max + 1) - 1);

            if ($start > $last || $utf && $start === 0xD800) {
                continue;
            }

            ksort($in);
            $key = implode(' ', array_keys($in));
            $kinds[$key][0] ??= $in;
            $kinds[$key][1][] = [$start, $last];
        }

        foreach ($kinds as [$in, $ranges]) {
            $kind = count($this->characters);
            $code = self::plainest($ranges);
            $this->ranges[] = $ranges;
            $this->characters[] = $utf ? Utf8::chr($code) : chr($code);
            $sets = [];

            foreach ($in as [$program, $set]) {
                $sets[$program][$set] = true;
            }

            $this->sets[] = $sets;
            $this->word[] = isset($sets[-1][1]);

            if (isset($sets[-1][0])) {
                $this->newline = $kind;
            }
        }
    }

    /**
     * @param list<array{int, int}> $ranges
     */
    private static function plainest(array $ranges): int
    {
        foreach (self::PLAIN as [$first, $last]) {
            foreach ($ranges as [$from, $to]) {
                if ($from <= $last && $to >= $first) {
                    return max($from, $first);
                }
            }
        }

        return $ranges[0][0];
    }

    public function kindOf(string $character): int
    {
        $code = $this->utf ? Utf8::ord($character) : ord($character);

        foreach ($this->ranges as $kind => $ranges) {
            foreach ($ranges as [$first, $last]) {
                if ($code >= $first && $code <= $last) {
                    return $kind;
                }
            }
        }

        throw new LogicException('Every character is of a kind.');
    }
}
