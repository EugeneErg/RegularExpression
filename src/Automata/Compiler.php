<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Automata;

use EugeneErg\RegularExpression\Ecma262\CodePoints;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Context;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\ExtendedCharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Syntax\Options;
use EugeneErg\RegularExpression\Syntax\Walker;

use function count;
use function in_array;

/**
 * Writes a pattern as a Program, from its end to its start: each part is given what comes after it.
 *
 * @internal
 */
final class Compiler
{
    /**
     * the most instructions: a{1000} of a long part is written out.
     */
    private const LARGEST = 4000;

    /**
     * iterations without a character are marked in the bits of an int.
     */
    private const LOOPS = 60;

    private Program $program;

    /**
     * @var array<string, int>
     */
    private array $sets = [];

    /**
     * @var array<int|string, array{Group, string}> the groups by number and name, with the options where they stand
     */
    private array $defined = [];

    /**
     * @var array<int|string, true> the groups being called
     */
    private array $calls = [];

    private function __construct(private readonly bool $utf, private readonly bool $endOnly, private bool $capture)
    {
        $this->program = new Program();
    }

    /**
     * @param bool $groups follow the groups too, not only whether there is a match and where
     *
     * @throws Unsupported
     */
    public static function compile(RegularExpression $regex, bool $groups): Program
    {
        $tree = $regex->syntaxTree();

        foreach ($tree->options as $option) {
            if (!in_array($option->name, ['UTF', 'UTF8'], true)) {
                throw new Unsupported('start options such as (*' . $option->name . ')');
            }
        }

        $compiler = new self($regex->isUtf(), str_contains($regex->modifiers, 'D'), $groups);
        $program = $compiler->program;
        $program->ucp = str_contains($regex->modifiers, 'u');
        Walker::walk($tree, static function (SyntaxNode $node, Context $context) use ($compiler): void {
            if ($node instanceof Group && $node->number !== null) {
                $compiler->defined[$node->number] ??= [$node, $context->options];

                if ($node->name !== null) {
                    $compiler->defined[$node->name] ??= [$node, $context->options];
                }
            }
        }, $regex->modifiers);
        $program->groups = $tree->groups;
        $options = new Options($regex->modifiers);
        $end = $compiler->add(Program::SAVE, $compiler->add(Program::ACCEPT), 1);
        $program->start = $compiler->add(Program::SAVE, $compiler->alternation($tree->body, $end, $options->current), 0);
        $program->search = $program->start;

        if (!str_contains($regex->modifiers, 'A')) {
            $program->search = $compiler->add(Program::SPLIT);
            $any = $compiler->add(Program::CHAR, $program->search, $compiler->set([[0, $regex->isUtf() ? CodePoints::MAX : 0xFF]]));
            $program->replace($program->search, new Instruction(Program::SPLIT, ways: [$program->start, $any]));
        }

        return $program;
    }

    /**
     * (?a) and (?r), since PCRE2 10.43, change which characters \d, \w and letters under i take.
     *
     * @throws Unsupported
     */
    private static function checkOptions(string $on): void
    {
        if (strpbrk($on, 'ar') !== false) {
            throw new Unsupported('(?' . $on . ')');
        }
    }

    /**
     * @param list<int> $ways
     *
     * @throws Unsupported
     */
    private function add(int $kind, int $next = 0, int $value = 0, int $exit = 0, bool $wanted = true, array $ways = []): int
    {
        $this->program->code[] = new Instruction($kind, $next, $value, $exit, $wanted, $ways);

        if (count($this->program->code) > self::LARGEST) {
            throw new Unsupported('a pattern this large');
        }

        return count($this->program->code) - 1;
    }

    /**
     * @param list<array{int, int}> $set
     */
    private function set(array $set): int
    {
        $key = serialize($set);

        if (!isset($this->sets[$key])) {
            $this->sets[$key] = count($this->program->sets);
            $this->program->sets[] = $set;
        }

        return $this->sets[$key];
    }

    /**
     * @throws Unsupported
     */
    private function alternation(Alternation $alternation, int $next, string $options): int
    {
        $ways = [];

        foreach ($alternation->branches as $branch) {
            // (?i) in a branch holds in the ones after it too
            [$ways[], $options] = $this->sequence($branch, $next, $options);
        }

        return count($ways) === 1 ? $ways[0] : $this->add(Program::SPLIT, ways: $ways);
    }

    /**
     * @return array{int, string} where it starts, and the options after it
     *
     * @throws Unsupported
     */
    private function sequence(Sequence $sequence, int $next, string $options): array
    {
        $current = new Options($options);
        $items = [];

        foreach ($sequence->items as $item) {
            if ($item instanceof OptionSetting) {
                self::checkOptions($item->on);
                $current->change($item->on, $item->off, $item->reset);
            } else {
                $items[] = [$item, $current->current];
            }
        }

        foreach (array_reverse($items) as [$item, $in]) {
            $next = $this->node($item, $next, $in);
        }

        return [$next, $current->current];
    }

    /**
     * @throws Unsupported
     */
    private function node(SyntaxNode $node, int $next, string $options): int
    {
        return match (true) {
            $node instanceof Alternation => $this->alternation($node, $next, $options),
            $node instanceof Sequence => $this->sequence($node, $next, $options)[0],
            $node instanceof Literal,
            $node instanceof CharacterClass,
            $node instanceof ExtendedCharacterClass,
            $node instanceof UnicodeProperty => $this->character($node, $next, $options),
            $node instanceof CharacterType => $this->type($node, $next, $options),
            $node instanceof Assertion => $this->assertion($node, $next, $options),
            $node instanceof Quantified => $this->quantified($node, $next, $options),
            $node instanceof Group => $this->group($node, $next, $options),
            $node instanceof Subroutine => $this->call($node, $next),
            $node instanceof Conditional => $this->conditional($node, $next, $options),
            $node instanceof Verb && in_array($node->name, ['FAIL', 'F'], true) && $node->argument === null => $this->add(Program::SPLIT),
            default => throw new Unsupported((string) $node),
        };
    }

    /**
     * @throws Unsupported
     */
    private function character(SyntaxNode $node, int $next, string $options): int
    {
        if ($node instanceof Literal && !str_contains($options, 'i')) {
            return $this->add(Program::CHAR, $next, $this->set([[$node->codePoint, $node->codePoint]]));
        }

        $flags = (str_contains($options, 'i') ? 'i' : '') . (str_contains($options, 's') ? 's' : '');

        return $this->add(Program::CHAR, $next, $this->set(CodePoints::of((string) $node, $this->utf, $flags, $this->program->ucp)));
    }

    /**
     * @throws Unsupported
     */
    private function type(CharacterType $node, int $next, string $options): int
    {
        if ($node->type === 'X' || $node->type === 'C' && $this->utf) {
            throw new Unsupported((string) $node);
        }

        if ($node->type !== 'R') {
            return $this->character($node, $next, $options);
        }

        $end = $this->add(Program::ACCEPT);
        $breaks = [[0x0A, 0x0D], [0x85, 0x85], ...($this->utf ? [[0x2028, 0x2029]] : [])];
        $pair = $this->add(Program::CHAR, $this->add(Program::CHAR, $end, $this->set([[0x0A, 0x0A]])), $this->set([[0x0D, 0x0D]]));

        return $this->add(Program::ATOMIC, $next, $this->add(Program::SPLIT, ways: [$pair, $this->add(Program::CHAR, $end, $this->set($breaks))]));
    }

    /**
     * @throws Unsupported
     */
    private function assertion(Assertion $node, int $next, string $options): int
    {
        $lines = str_contains($options, 'm');
        $kind = match ($node->text) {
            '^' => $lines ? Program::LINE_START : Program::START,
            '\\A' => Program::START,
            '$' => $lines ? Program::LINE_END : ($this->endOnly ? Program::END : Program::END_OR_LAST_NEWLINE),
            '\\Z' => Program::END_OR_LAST_NEWLINE,
            '\\z' => Program::END,
            '\\b' => Program::BOUNDARY,
            '\\B' => Program::NOT_BOUNDARY,
            '\\G' => Program::OFFSET,
            '[[:<:]]' => Program::WORD_START,
            '[[:>:]]' => Program::WORD_END,
            default => throw new Unsupported($node->text),
        };
        $this->program->asserts[$kind] = true;

        return $this->add(Program::ASSERT, $next, $kind);
    }

    /**
     * @throws Unsupported
     */
    private function quantified(Quantified $node, int $next, string $options): int
    {
        if ($node->mode === Quantified::POSSESSIVE) {
            return $this->add(
                Program::ATOMIC,
                $next,
                $this->quantified(new Quantified($node->node, $node->min, $node->max), $this->add(Program::ACCEPT), str_replace('U', '', $options)),
            );
        }

        $lazy = ($node->mode === Quantified::LAZY) !== str_contains($options, 'U');
        $ways = static fn (int $in, int $out): array => $lazy ? [$out, $in] : [$in, $out];
        $copies = $node->min;

        if ($node->max === null) {
            // the last copy that must be there is the one that repeats
            $again = $this->add(Program::SPLIT);

            if ($node->node->getMinLength() === 0) {
                $loop = $this->program->loops++;

                if ($loop >= self::LOOPS) {
                    throw new Unsupported('this many loops that may match nothing');
                }

                $body = $this->add(Program::ENTER, $this->node($node->node, $this->add(Program::AGAIN, $again, $loop, $next), $options), $loop);
            } else {
                $body = $this->node($node->node, $again, $options);
            }

            $this->program->replace($again, new Instruction(Program::SPLIT, ways: $ways($body, $next)));
            $next = $node->min === 0 ? $again : $body;
            $copies = max(0, $node->min - 1);
        } else {
            $out = $next;

            for ($i = $node->min; $i < $node->max; ++$i) {
                $next = $this->add(Program::SPLIT, ways: $ways($this->node($node->node, $next, $options), $out));
            }
        }

        for ($i = 0; $i < $copies; ++$i) {
            $next = $this->node($node->node, $next, $options);
        }

        return $next;
    }

    /**
     * @throws Unsupported
     */
    private function group(Group $node, int $next, string $options): int
    {
        $inside = new Options($options);
        $inside->change($node->on, $node->off, $node->reset);

        switch ($node->kind) {
            case Group::NON_CAPTURING:
                self::checkOptions($node->on);

                // no break
            case Group::BRANCH_RESET:
                return $this->alternation($node->body, $next, $inside->current);

            case Group::CAPTURING:
                if (!$this->capture || $node->number === null) {
                    return $this->alternation($node->body, $next, $inside->current);
                }

                // the start is set with the end: a group entered and left without its end keeps the old text
                $close = $this->add(Program::SAVE, $next, 2 * $node->number + 1);

                return $this->add(Program::SAVE, $this->alternation($node->body, $close, $inside->current), -$node->number);

            case Group::ATOMIC:
                return $this->add(Program::ATOMIC, $next, $this->alternation($node->body, $this->add(Program::ACCEPT), $inside->current));

            default:
                [$id, $wanted] = $this->look($node, $inside->current);

                return $this->add(Program::LOOK, $next, $id, wanted: $wanted);
        }
    }

    /**
     * @return array{int, bool} the lookaround, and whether it must match
     *
     * @throws Unsupported
     */
    private function look(Group $node, string $options): array
    {
        [$behind, $wanted] = match ($node->kind) {
            Group::LOOKAHEAD, Group::NON_ATOMIC_LOOKAHEAD => [false, true],
            Group::NEGATIVE_LOOKAHEAD => [false, false],
            Group::LOOKBEHIND, Group::NON_ATOMIC_LOOKBEHIND => [true, true],
            Group::NEGATIVE_LOOKBEHIND => [true, false],
            default => throw new Unsupported('a ' . $node->kind),
        };

        if ($this->capture && $wanted && Walker::any($node->body, static fn (mixed $inner): bool => $inner instanceof Group && $inner->number !== null)) {
            throw new Unsupported('a group captured inside a lookaround');
        }

        $capture = $this->capture;
        $this->capture = false;
        $id = count($this->program->looks);
        $this->program->looks[] = [$behind, 0];
        $before = count($this->program->code);
        $this->program->looks[$id] = [$behind, $this->alternation($node->body, $this->add(Program::ACCEPT), $options)];
        $this->capture = $capture;

        for ($at = $before; $behind && $at < count($this->program->code); ++$at) {
            if ($this->program->code[$at]->kind === Program::ATOMIC) {
                throw new Unsupported('an atomic group inside a lookbehind');
            }
        }

        return [$id, $wanted];
    }

    /**
     * A call is the group's pattern in this place; what it captures is forgotten.
     *
     * @throws Unsupported
     */
    private function call(Subroutine $node, int $next): int
    {
        $called = $this->defined[$node->group] ?? null;

        if ($called === null || $node->returns !== []) {
            throw new Unsupported((string) $node);
        }

        [$group, $options] = $called;
        $number = (int) $group->number;

        if (isset($this->calls[$number]) || Walker::any($group->body, static fn (mixed $inner): bool => $inner instanceof Subroutine
            && ($inner->group === 0 || $inner->group === $number || $inner->group === $group->name))) {
            throw new Unsupported('recursion');
        }

        $this->calls[$number] = true;
        $capture = $this->capture;
        $this->capture = false;
        $start = $this->group($group, $next, $options);
        $this->capture = $capture;
        unset($this->calls[$number]);

        return $start;
    }

    /**
     * @throws Unsupported
     */
    private function conditional(Conditional $node, int $next, string $options): int
    {
        if ($node->condition === 'DEFINE') {
            return $next;
        }

        if (!$node->condition instanceof Group || $node->callout !== null) {
            throw new Unsupported('a condition on a group');
        }

        [$id, $wanted] = $this->look($node->condition, $options);
        [$yes, $options] = $this->sequence($node->body->branches[0], $next, $options);
        $no = isset($node->body->branches[1]) ? $this->sequence($node->body->branches[1], $next, $options)[0] : $next;

        return $this->add(Program::SPLIT, ways: [
            $this->add(Program::LOOK, $yes, $id, wanted: $wanted),
            $this->add(Program::LOOK, $no, $id, wanted: !$wanted),
        ]);
    }
}
