<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Lsp;

use EugeneErg\RegularExpression\Text\Utf8;
use PhpParser\Node\Scalar\String_;

use function chr;
use function count;
use function in_array;
use function is_string;
use function strlen;

/**
 * A quoted string in the code, with where each byte of its value is written.
 *
 * @internal
 */
final class Literal
{
    private const DOUBLE = '{\\\\(?:[\\\\$"nrtvfe]|[0-7]{1,3}|x[0-9A-Fa-f]{1,2}|u\\{[0-9A-Fa-f]+\\})|.}s';

    private const SINGLE = '{\\\\[\\\\\']|.}s';

    /**
     * @param list<int> $places the byte of the file each byte of the value is written at, and the closing quote
     */
    private function __construct(private readonly string $quote, public readonly string $value, private readonly array $places)
    {
    }

    /**
     * Null for a heredoc, whose lines are not in the file as they are in the value.
     */
    public static function of(String_ $node): self|null
    {
        $raw = $node->getAttribute('rawValue');

        if (!is_string($raw) || preg_match('{^[bB]?([\'"])}', $raw, $open) !== 1) {
            return null;
        }

        $at = $node->getStartFilePos() + strlen($open[0]);
        $places = [];
        $value = '';
        preg_match_all($open[1] === '"' ? self::DOUBLE : self::SINGLE, substr($raw, strlen($open[0]), -1), $pieces);

        foreach ($pieces[0] as $piece) {
            $read = strlen($piece) === 1 ? $piece : self::read($piece, $open[1]);
            $value .= $read;

            for ($i = strlen($read); $i > 0; --$i) {
                $places[] = $at;
            }

            $at += strlen($piece);
        }

        return $value === $node->value ? new self($open[1], $value, [...$places, $at]) : null;
    }

    private static function read(string $piece, string $quote): string
    {
        if ($quote === "'") {
            return $piece[1];
        }

        return match (true) {
            str_contains('\\$"', $piece[1]) => $piece[1],
            $piece[1] === 'u' => Utf8::chr((int) hexdec(substr($piece, 3, -1))),
            $piece[1] === 'x' => chr((int) hexdec(substr($piece, 2))),
            ctype_digit($piece[1]) => chr((int) octdec(substr($piece, 1))&0xFF),
            default => ['n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", 'f' => "\f", 'e' => "\e"][$piece[1]] ?? '',
        };
    }

    /**
     * Where in the file bytes of the value are: from the first, to the end of the last.
     *
     * @return array{int, int}
     */
    public function place(int $offset, int $length): array
    {
        $last = count($this->places) - 1;

        return [$this->places[min($offset, $last)], $this->places[min($offset + $length, $last)]];
    }

    /**
     * The byte of the value written at a byte of the file; null outside the quotes.
     */
    public function offset(int $place): int|null
    {
        foreach ($this->places as $offset => $at) {
            if ($at >= $place) {
                return $place < $this->places[0] ? null : $offset;
            }
        }

        return null;
    }

    /**
     * What to write in the file for a part of the value to become another: null when it would not read back so.
     *
     * @param bool $lines line breaks are written as such, not as \n
     */
    public function write(int $offset, int $length, string $new, bool $lines = false): string|null
    {
        $after = substr($this->value, $offset + $length, 1);
        $written = $this->quote === '"'
            ? addcslashes($new, $lines ? '\\"$' : "\\\"\$\n\r\t")
            // a backslash is itself before anything but a backslash, a quote and the end
            : (string) preg_replace(['{\\\\(?=\\\\|\'|$)}D', '{\'}'], ['\\\\\\\\', '\\\\\''], $new);

        if ($this->quote === "'" && !in_array($after, ['', '\\', "'"], true) && str_ends_with($new, '\\')) {
            return null;
        }

        return $written;
    }
}
