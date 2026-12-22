<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Diagram;

use function array_map;
use function array_shift;
use function ceil;
use function count;
use function htmlspecialchars;
use function intdiv;
use function max;
use function mb_strwidth;
use function sprintf;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;

/**
 * The shapes of a railroad diagram and how they stand together.
 *
 * @internal
 */
final class Layout
{
    /**
     * the width of a character of the font, 13 px monospace.
     */
    private const CHARACTER = 7.9;

    private const SMALL_CHARACTER = 6.7;

    private const LINE = 18;

    private const GAP = 14;

    private const RADIUS = 9;

    private const RAIL = 26;

    /**
     * A box with text, one line or more.
     *
     * @param non-empty-list<string> $lines
     */
    public static function box(array $lines, string $class, string $title = ''): Part
    {
        $width = (int) ceil(max(array_map(static fn (string $line): int => mb_strwidth($line, 'UTF-8'), $lines)) * self::CHARACTER) + 20;
        $half = intdiv(count($lines) * self::LINE + 10, 2);

        return new Part($width, $half, $half, static function (int $x, int $y) use ($lines, $class, $title, $width, $half): string {
            $svg = sprintf('<g class="%s">', $class) . ($title === '' ? '' : '<title>' . self::escape($title) . '</title>')
                . sprintf('<rect x="%d" y="%d" width="%d" height="%d" rx="%d"/>', $x, $y - $half, $width, 2 * $half, $class === 'text' ? 13 : 4);

            foreach ($lines as $index => $line) {
                $svg .= sprintf('<text x="%d" y="%d">%s</text>', $x + intdiv($width, 2), $y - $half + 5 + self::LINE * $index + 13, self::escape($line));
            }

            return $svg . '</g>';
        });
    }

    /**
     * Only the line.
     */
    public static function nothing(int $width = 20): Part
    {
        return new Part($width, 6, 6, static fn (int $x, int $y): string => self::path(sprintf('M%d %dh%d', $x, $y, $width)));
    }

    /**
     * One after the other.
     *
     * @param list<Part> $parts
     */
    public static function row(array $parts): Part
    {
        if ($parts === []) {
            return self::nothing();
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        $width = self::GAP * (count($parts) - 1) + array_sum(array_map(static fn (Part $part): int => $part->width, $parts));

        return new Part($width, self::up($parts), self::down($parts), static function (int $x, int $y) use ($parts): string {
            $svg = '';

            foreach ($parts as $index => $part) {
                if ($index > 0) {
                    $svg .= self::path(sprintf('M%d %dh%d', $x, $y, self::GAP));
                    $x += self::GAP;
                }

                $svg .= $part->at($x, $y);
                $x += $part->width;
            }

            return $svg;
        });
    }

    /**
     * One after the other, on as many rows as the width asks for.
     *
     * @param list<Part> $parts
     *
     * @return non-empty-list<Part>
     */
    public static function rows(array $parts, int $width): array
    {
        $row = self::row($parts);

        // a little wider is easier to read than an end alone in a row
        if ($row->width <= $width * 1.2) {
            return [$row];
        }

        $rows = [];
        $current = [];
        $filled = 0;

        foreach ($parts as $part) {
            if ($current !== [] && $filled + self::GAP + $part->width > $width) {
                $rows[] = self::row($current);
                $current = [];
                $filled = 0;
            }

            $current[] = $part;
            $filled += $part->width + self::GAP;
        }

        return [...$rows, self::row($current)];
    }

    /**
     * One of them: the first on the line, the others under it.
     *
     * @param non-empty-list<Part> $parts
     */
    public static function choice(array $parts): Part
    {
        if (count($parts) === 1) {
            return $parts[0];
        }

        $first = array_shift($parts);
        $inner = max($first->width, ...array_map(static fn (Part $part): int => $part->width, $parts));
        $down = $first->down;

        foreach ($parts as $part) {
            $down += 10 + $part->up + $part->down;
        }

        return new Part($inner + 2 * self::RAIL, $first->up, $down, static function (int $x, int $y) use ($first, $parts, $inner): string {
            $r = self::RADIUS;
            $right = $x + $inner + 2 * self::RAIL;
            $svg = self::line($x, $y, self::RAIL) . $first->at($x + self::RAIL, $y) . self::line($x + self::RAIL + $first->width, $y, $right - $x - self::RAIL - $first->width);
            $at = $y + $first->down;

            foreach ($parts as $part) {
                $at += 10 + $part->up;
                $svg .= self::path(sprintf('M%d %dq%d 0 %d %dV%dq0 %d %d %dH%d', $x, $y, $r, $r, $r, $at - $r, $r, $r, $r, $x + self::RAIL))
                    . $part->at($x + self::RAIL, $at)
                    . self::path(sprintf('M%d %dH%dq%d 0 %d %dV%dq0 %d %d %d', $x + self::RAIL + $part->width, $at, $right - 2 * $r, $r, $r, -$r, $y + $r, -$r, $r, -$r));
                $at += $part->down;
            }

            return $svg;
        });
    }

    /**
     * Repeated: a way over it when it may be left out, a way back under it when it may come again.
     */
    public static function repeat(Part $part, bool $optional, bool $again, string $label): Part
    {
        $text = (int) ceil(mb_strwidth($label, 'UTF-8') * self::SMALL_CHARACTER);
        $inner = max($part->width, $text);
        $over = $part->up + 10;
        $under = $part->down + 10;
        $up = $optional ? $over + ($again || $label === '' ? 2 : 16) : $part->up;
        $down = $again ? $under + ($label === '' ? 6 : 18) : $part->down;

        return new Part($inner + 2 * self::RAIL, $up, $down, static function (int $x, int $y) use ($part, $optional, $again, $label, $inner, $over, $under): string {
            $r = self::RADIUS;
            $left = $x + self::RAIL;
            $right = $left + $inner;
            $end = $right + self::RAIL;
            $start = $left + intdiv($inner - $part->width, 2);
            $middle = $left + intdiv($inner, 2);
            $svg = self::line($x, $y, $start - $x) . $part->at($start, $y) . self::line($start + $part->width, $y, $end - $start - $part->width);

            if ($optional) {
                $svg .= self::path(sprintf(
                    'M%d %dq%d 0 %d %dV%dq0 %d %d %dH%dq%d 0 %d %dV%dq0 %d %d %d',
                    $x,
                    $y,
                    $r,
                    $r,
                    -$r,
                    $y - $over + $r,
                    -$r,
                    $r,
                    -$r,
                    $end - 2 * $r,
                    $r,
                    $r,
                    $r,
                    $y - $r,
                    $r,
                    $r,
                    $r,
                ));
            }

            if ($again) {
                // from right to left, with an arrow
                $svg .= self::path(sprintf(
                    'M%d %dq%d 0 %d %dV%dq0 %d %d %dH%dq%d 0 %d %dV%dq0 %d %d %d',
                    $right,
                    $y,
                    $r,
                    $r,
                    $r,
                    $y + $under - $r,
                    $r,
                    -$r,
                    $r,
                    $left,
                    -$r,
                    -$r,
                    -$r,
                    $y + $r,
                    -$r,
                    $r,
                    -$r,
                )) . sprintf('<path class="arrow" d="M%d %dl7 -4v8z"/>', $middle - 3, $y + $under);
            }

            if ($label !== '') {
                $svg .= sprintf('<text class="note" x="%d" y="%d">%s</text>', $middle, $again ? $y + $under + 14 : $y - $over - 5, self::escape($label));
            }

            return $svg;
        });
    }

    /**
     * A frame with a caption.
     */
    public static function frame(Part $part, string $label, string $class): Part
    {
        $text = (int) ceil(mb_strwidth($label, 'UTF-8') * self::SMALL_CHARACTER) + 16;
        $inner = max($part->width + 20, $text);

        return new Part($inner, $part->up + 26, $part->down + 8, static function (int $x, int $y) use ($part, $label, $class, $inner): string {
            $start = $x + intdiv($inner - $part->width, 2);

            return sprintf('<g class="%s"><rect class="frame" x="%d" y="%d" width="%d" height="%d" rx="6"/>', $class, $x, $y - $part->up - 26, $inner, $part->up + $part->down + 34)
                . sprintf('<text class="caption" x="%d" y="%d">%s</text></g>', $x + 8, $y - $part->up - 11, self::escape($label))
                . self::line($x, $y, $start - $x) . $part->at($start, $y) . self::line($start + $part->width, $y, $x + $inner - $start - $part->width);
        });
    }

    /**
     * The whole picture: the rows, the line going from the end of one to the start of the next, and its ends.
     *
     * @param non-empty-list<Part> $rows
     * @param string $note a line under it
     */
    public static function svg(array $rows, string $title, string $note = ''): string
    {
        $margin = 16;
        $ends = 22;
        $r = self::RADIUS;
        $x = $margin + $ends;
        $inner = max(array_map(static fn (Part $row): int => $row->width, $rows));
        $y = $margin;
        $body = '';

        foreach ($rows as $index => $row) {
            $y += max($row->up, 8);
            $end = $x + $row->width;
            $body .= $index === 0 ? self::end($margin + 5, $y) . self::line($margin + 5, $y, $ends - 5) : '';
            $body .= $row->at($x, $y);

            if (!isset($rows[$index + 1])) {
                $body .= self::line($end, $y, $ends - 5) . self::end($end + $ends - 5, $y);
                $y += max($row->down, 8);

                break;
            }

            $between = $y + $row->down + self::GAP;
            $next = $between + self::GAP + max($rows[$index + 1]->up, 8);
            $body .= self::path(sprintf(
                'M%d %dH%dq%d 0 %d %dV%dq0 %d %d %dH%dq%d 0 %d %dV%dq0 %d %d %d',
                $end,
                $y,
                $x + $inner,
                $r,
                $r,
                $r,
                $between - $r,
                $r,
                -$r,
                $r,
                $x,
                -$r,
                -$r,
                $r,
                $next - $r,
                $r,
                $r,
                $r,
            ));
            $y = $between + self::GAP;
        }

        if ($note !== '') {
            $y += 20;
            $body .= sprintf('<text class="caption" x="%d" y="%d">%s</text>', $margin, $y, self::escape($note));
        }

        $width = max($inner + 2 * $x, $margin * 2 + (int) ceil(mb_strwidth($note, 'UTF-8') * self::SMALL_CHARACTER));
        $height = $y + $margin;
        // the styles hold in the picture only: it may stand in a page
        $style = '.regex-diagram{--line:#64748b;--ink:#0f172a;--paper:#fff;--text:#dcfce7;--text-line:#16a34a;--set:#dbeafe;--set-line:#2563eb;'
            . '--place:#f1f5f9;--place-line:#64748b;--call:#ffedd5;--call-line:#ea580c;--group:#94a3b8;--look:#a855f7}'
            . '@media (prefers-color-scheme:dark){.regex-diagram{--line:#94a3b8;--ink:#e2e8f0;--paper:#0f172a;--text:#14532d;--text-line:#22c55e;--set:#1e3a8a;'
            . '--set-line:#60a5fa;--place:#1e293b;--place-line:#94a3b8;--call:#7c2d12;--call-line:#fb923c;--group:#64748b;--look:#c084fc}}';

        foreach ([
            'path' => 'fill:none;stroke:var(--line);stroke-width:2',
            '.arrow' => 'fill:var(--line);stroke:none',
            '.end' => 'fill:var(--line)',
            '.paper' => 'fill:var(--paper)',
            'text' => 'font:13px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;fill:var(--ink);text-anchor:middle',
            '.note' => 'font-size:11px',
            '.caption' => 'font-size:11px;text-anchor:start',
            '.text>rect' => 'fill:var(--text);stroke:var(--text-line)',
            '.set>rect' => 'fill:var(--set);stroke:var(--set-line)',
            '.place>rect' => 'fill:var(--place);stroke:var(--place-line)',
            '.call>rect' => 'fill:var(--call);stroke:var(--call-line)',
            '.group>.frame' => 'fill:none;stroke:var(--group);stroke-dasharray:4 3',
            '.look>.frame' => 'fill:none;stroke:var(--look);stroke-dasharray:4 3',
        ] as $selector => $rules) {
            $style .= '.regex-diagram ' . $selector . '{' . $rules . '}';
        }

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" class="regex-diagram" width="%1$d" height="%2$d" viewBox="0 0 %1$d %2$d" role="img">', $width, $height)
            . '<title>' . self::escape($title) . '</title><style>' . $style . '</style>'
            . sprintf('<rect class="paper" width="%d" height="%d"/>', $width, $height)
            . $body
            . "</svg>\n";
    }

    /**
     * @param non-empty-list<Part> $parts
     */
    private static function up(array $parts): int
    {
        return max(array_map(static fn (Part $part): int => $part->up, $parts));
    }

    /**
     * @param non-empty-list<Part> $parts
     */
    private static function down(array $parts): int
    {
        return max(array_map(static fn (Part $part): int => $part->down, $parts));
    }

    private static function line(int $x, int $y, int $width): string
    {
        return $width === 0 ? '' : self::path(sprintf('M%d %dh%d', $x, $y, $width));
    }

    private static function end(int $x, int $y): string
    {
        return sprintf('<circle class="end" cx="%d" cy="%d" r="5"/>', $x, $y);
    }

    private static function path(string $commands): string
    {
        return '<path d="' . $commands . '"/>';
    }

    private static function escape(string $text): string
    {
        // XML takes no control characters and no U+FFFE and U+FFFF, escaped or not
        return (string) preg_replace('{[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]|\\xEF\\xBF[\\xBE\\xBF]}', "\u{FFFD}", htmlspecialchars($text, ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'));
    }
}
