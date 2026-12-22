<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Lsp;

use function count;
use function strlen;

use const PREG_OFFSET_CAPTURE;

/**
 * The text of a file, with places in it as the protocol counts them: lines, and UTF-16 code units in a line.
 *
 * @internal
 */
final class Text
{
    /**
     * @var list<int> the byte each line starts at
     */
    private array $lines = [0];

    public function __construct(public readonly string $source)
    {
        // \r\n, \n and \r end a line
        preg_match_all('{\\r\\n|\\n|\\r}', $source, $breaks, PREG_OFFSET_CAPTURE);

        foreach ($breaks[0] as [$break, $offset]) {
            $this->lines[] = $offset + strlen($break);
        }
    }

    /**
     * The UTF-16 code units of the text: a character of four bytes takes two.
     */
    private static function units(string $text): int
    {
        return strlen($text) - (int) preg_match_all('{[\\x80-\\xBF]}', $text) + (int) preg_match_all('{[\\xF0-\\xF7]}', $text);
    }

    /**
     * @return array{line: int, character: int}
     */
    public function position(int $offset): array
    {
        $low = 0;
        $high = count($this->lines) - 1;

        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);

            if ($this->lines[$middle] <= $offset) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return ['line' => $low, 'character' => self::units(substr($this->source, $this->lines[$low], $offset - $this->lines[$low]))];
    }

    /**
     * @return array{start: array{line: int, character: int}, end: array{line: int, character: int}}
     */
    public function range(int $from, int $to): array
    {
        return ['start' => $this->position($from), 'end' => $this->position($to)];
    }

    public function offset(int $line, int $character): int
    {
        if (!isset($this->lines[$line])) {
            return strlen($this->source);
        }

        $start = $this->lines[$line];
        $text = substr($this->source, $start, ($this->lines[$line + 1] ?? strlen($this->source)) - $start);
        preg_match_all('{[\\x00-\\x7F]|[\\xC0-\\xFF][\\x80-\\xBF]*+|[\\x80-\\xBF]}', $text, $characters);

        foreach ($characters[0] as $one) {
            if ($character <= 0) {
                break;
            }

            $character -= self::units($one);
            $start += strlen($one);
        }

        return $start;
    }
}
