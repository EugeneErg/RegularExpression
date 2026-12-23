<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\ReDoS;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;
use EugeneErg\RegularExpression\Text\Utf8;
use Random\Engine\Mt19937;
use Random\Randomizer;

use function array_slice;
use function count;

/**
 * The inputs worth trying on a repeat: text that leads to it, a short piece it matches, many times, and an
 * ending that makes the match fail.
 *
 * @internal
 */
final class Inputs
{
    /**
     * pieces tried for one repeat, at most.
     */
    public const PUMPS = 16;

    /**
     * later repeats it is tried with.
     */
    private const LATER = 3;

    /**
     * characters most classes have one of, those seldom an ending last.
     */
    private const CHARACTERS = ['a', 'A', '0', '-', '_', '.', '/', ':', ',', ';', '=', '"', "'", '<', '>', '(', ')', '[', ']', '{', '}', '#', '?', '&', '%', '@', '*', '+', '$', '\\', '|', "\t", "\n", ' '];

    /**
     * @param string $options the start options of the pattern, as written
     */
    public function __construct(private readonly RegularExpression $regex, private readonly string $options)
    {
    }

    private static function generator(): StringGenerator
    {
        return new StringGenerator(maxRepetition: 2, attempts: 30, randomizer: new Randomizer(new Mt19937(1)));
    }

    private static function edge(SyntaxNode $item): Quantified|null
    {
        return $item instanceof Quantified && ($item->max === null || $item->max >= 16) ? $item : null;
    }

    /**
     * A character that [^…] names.
     */
    private static function excluded(SyntaxNode $node): string|null
    {
        foreach ($node instanceof CharacterClass && $node->negative ? $node->items : [] as $item) {
            if ($item instanceof Literal) {
                return $item->value();
            }
        }

        return null;
    }

    /**
     * @param list<array{Sequence, int}> $path the sequences on the way to the repeat and the place in each
     */
    public function of(Quantified $quantified, array $path): Shape
    {
        $before = '';

        foreach ($path as [$sequence, $index]) {
            $before .= implode('', array_map(strval(...), array_slice($sequence->items, 0, $index)));
        }

        $lead = $this->sample($this->options . $before);
        $rest = $this->rest($path);
        // ^\s*(.*?)\s*$: a repeat before this one would take the pieces, but for a character it does not
        $own = array_values(array_filter($this->characters($this->options . $quantified->node), static fn (string $character): bool => trim($character) !== ''))[0] ?? null;

        return new Shape(
            $lead,
            $own === null || $lead . $own === $lead ? null : $lead . $own,
            // \s+(.*?)\n: the character the match must end with is there, but before the repeat
            $rest === '' ? null : $lead . Utf8::substring($rest, -1),
            array_slice(array_values(array_unique([
                ...$this->shared($quantified, $path),
                ...$this->pumps($quantified->node),
                // [a-z-]+--x-s3$: all that follows can be taken by the repeat
                ...$rest === '' ? [] : [$rest],
            ])), 0, self::PUMPS),
            $this->endings($quantified, $rest, $path),
        );
    }

    /**
     * What a match can end with after the repeat. In (?=(a+)+$)b the end of the lookahead and what follows it
     * are no text together: then without the innermost parts.
     *
     * @param list<array{Sequence, int}> $path
     */
    private function rest(array $path): string
    {
        for ($from = count($path) - 1; $from >= 0; --$from) {
            $after = '';

            for ($level = $from; $level >= 0; --$level) {
                [$sequence, $index] = $path[$level];
                $after .= implode('', array_map(strval(...), array_slice($sequence->items, $index + 1)));
            }

            $rest = $after === '' ? '' : $this->sample($this->options . $after);

            if ($after === '' || $rest !== '') {
                return $rest;
            }
        }

        return '';
    }

    /**
     * What makes the match fail after the repeats: a character none of them takes, and what the pattern ends
     * with, or PCRE sees at once that it is not there.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return list<string>
     */
    private function endings(Quantified $quantified, string $rest, array $path): array
    {
        $breaks = ['!', "\n"];
        $each = [];

        foreach ([$quantified, ...$this->repeats($path)] as $repeat) {
            // [^?]* takes a line break and goes on: a ? ends it
            $other = array_values(array_diff(self::CHARACTERS, $this->characters($this->options . $repeat->node)))[0] ?? self::excluded($repeat->node);

            if ($other !== null) {
                $breaks[] = $other;
                $each[] = $other;
            }
        }

        $breaks[] = implode('', array_unique($each));
        $breaks[] = implode('', array_unique($each)) . "\n";
        $breaks[] = "\x00";
        $last = $rest === '' ? '' : Utf8::substring($rest, -1);
        $endings = [];

        foreach (array_unique([$last, '!', $rest, '']) as $end) {
            foreach (array_unique($breaks) as $break) {
                $endings[] = $break . $end;
            }
        }

        // what the pattern ends with, and not at the end
        return array_values(array_unique([...$endings, '', $last . '!', $rest . '!', $rest . "\n\n!"]));
    }

    /**
     * The long repeats after this one, a few.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return list<Quantified>
     */
    private function repeats(array $path): array
    {
        $found = [];

        foreach ($this->following($path) as $item) {
            $repeat = self::edge($item);

            if ($repeat !== null) {
                $found[] = $repeat;
            }

            if (count($found) === self::LATER) {
                break;
            }
        }

        return $found;
    }

    /**
     * Strings that this repeat matches and a later one too, with what is between them: they can be shared out
     * between the two at every place. For (.+)\[(.+) it is "[", for \w+\d+ a digit.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return list<string>
     */
    private function shared(Quantified $quantified, array $path): array
    {
        $own = $this->characters($this->options . $quantified->node);
        $found = [];
        $between = '';
        $later = 0;

        foreach ($this->following($path) as $item) {
            $repeat = self::edge($item);

            if ($repeat !== null) {
                $middle = $this->sample($this->options . $between);
                $common = array_values(array_intersect($own, $this->characters($this->options . $repeat->node)));

                if ($middle !== '') {
                    $found[] = $middle;
                    $found[] = $middle . ($common[0] ?? $own[0] ?? '');
                    // \bchecked\b: the next one starts after what is no letter
                    $found[] = $middle . ($common[count($common) - 1] ?? '');
                } else {
                    $found = [...$found, ...array_slice($common, 0, 1), ...array_slice($common, -1)];
                }

                if (++$later === self::LATER) {
                    break;
                }
            }

            $between .= $item;
        }

        return $found;
    }

    /**
     * What comes after the repeat in a match, in order.
     *
     * @param list<array{Sequence, int}> $path
     *
     * @return iterable<SyntaxNode>
     */
    private function following(array $path): iterable
    {
        foreach (array_reverse($path) as [$sequence, $index]) {
            foreach (array_slice($sequence->items, $index + 1) as $item) {
                yield from $this->opened($item);
            }
        }
    }

    /**
     * An item, or what is in it when there is a long repeat inside: (\.(.*))? is a dot and a repeat.
     *
     * @return iterable<SyntaxNode>
     */
    private function opened(SyntaxNode $item): iterable
    {
        $group = $item instanceof Quantified && self::edge($item) === null ? $item->node : $item;

        if ($group instanceof Group && !$group->isAssertion()) {
            foreach ($group->body->branches as $branch) {
                if (Walker::any($branch, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof SyntaxNode && self::edge($node) !== null)) {
                    foreach ($branch->items as $inner) {
                        yield from $this->opened($inner);
                    }

                    return;
                }
            }
        }

        yield $item;
    }

    /**
     * The characters of a few that a part matches alone.
     *
     * @return list<string>
     */
    private function characters(string $part): array
    {
        try {
            $part = new RegularExpression('(?:' . $part . ')', str_replace('A', '', $this->regex->modifiers), $this->regex->openDelimiter);
        } catch (RegularExpressionException) {
            return [];
        }

        $found = [];

        // each on its own: together they would be read as words
        foreach (self::CHARACTERS as $character) {
            if (@preg_match((string) $part, $character, $match) === 1 && $match[0] === $character) {
                $found[] = $character;
            }
        }

        return $found;
    }

    /**
     * A string that a part of the pattern matches, '' if none is found.
     */
    private function sample(string $part): string
    {
        if ($part === '') {
            return '';
        }

        try {
            $regex = new RegularExpression($part, $this->regex->modifiers, $this->regex->openDelimiter);
            $least = $regex->syntaxTree()->getMinLength();
        } catch (RegularExpressionException) {
            // a backreference to a group elsewhere …
            return '';
        }

        // the shortest: the piece repeated is to be short, and nothing in it to stop at
        foreach ([$least, $least + 2, max(40, 2 * $least)] as $most) {
            try {
                $sample = self::generator()->generate($regex, maxLength: $most);
                $plain = (string) preg_replace('{\\s}', ' ', $sample);

                return @preg_match((string) $regex, $plain, $match) === 1 && $match[0] === $plain ? $plain : $sample;
            } catch (RegularExpressionException) {
                // a lookbehind that needs more text …
            }
        }

        return '';
    }

    /**
     * Short strings the repeated part matches: the piece repeated in the input.
     *
     * @return list<string>
     */
    private function pumps(SyntaxNode $node): array
    {
        $part = $this->options . $node;

        try {
            $repeated = new RegularExpression($part, $this->regex->modifiers, $this->regex->openDelimiter);
        } catch (RegularExpressionException) {
            return [];
        }

        // one of each alternative, however long, then a few different strings, as many as there are: (a|aa) has two
        $strings = $this->alternatives($node);
        $generator = self::generator();

        for ($try = 0; $try < 8 && count($strings) < self::PUMPS / 2; ++$try) {
            try {
                $strings[] = $generator->generate($repeated, 1, 4);
            } catch (RegularExpressionException) {
                break;
            }
        }

        // single characters first: the shortest pieces need the fewest repeats
        $characters = [];

        foreach ($strings as $string) {
            $characters[] = Utf8::substring($string, 0, 1);
        }

        return array_values(array_unique([...$characters, ...$strings]));
    }

    /**
     * @return list<string>
     */
    private function alternatives(SyntaxNode $node): array
    {
        while ($node instanceof Group && count($node->body->branches) === 1 && count($node->body->branches[0]->items) === 1) {
            $node = $node->body->branches[0]->items[0];
        }

        $strings = [];

        foreach ($node instanceof Group ? array_slice($node->body->branches, 0, 4) : [] as $branch) {
            $strings[] = $this->sample($this->options . $branch);
        }

        return array_values(array_filter(array_unique($strings), static fn (string $string): bool => $string !== ''));
    }
}
