<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Transpile;

use EugeneErg\RegularExpression\Ecma262\CodePoints;
use EugeneErg\RegularExpression\Ecma262\IssueKind;
use EugeneErg\RegularExpression\Ecma262\Writer;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Options;
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_intersect_key;
use function array_search;
use function array_unique;
use function count;
use function implode;
use function in_array;
use function is_int;
use function is_string;
use function preg_match;
use function str_contains;

/**
 * A pattern for Python's re. It backtracks as PCRE does and has atomic groups, possessive repeats
 * (both since 3.11) and conditionals; a lookbehind there has one width.
 *
 * @internal
 */
final class PythonWriter extends Writer
{
    protected const bool EMULATES_ATOMIC = false;

    /**
     * the pattern uses an atomic group or a possessive repeat.
     */
    public bool $atomic = false;

    /**
     * @var array<int, true> the groups that have ended before the place written
     */
    private array $closed = [];

    public function __construct(RegularExpression $regex)
    {
        parent::__construct($regex, true, new PythonNotation());
    }

    protected function language(): string
    {
        return 'Python';
    }

    protected function open(Group $group): string
    {
        return $group->name === null ? '(' : '(?P<' . $group->name . '>';
    }

    protected function atomic(Group $group, string $body, int $number): array
    {
        $this->atomic = true;

        return ['(?>' . $body . ')', true];
    }

    protected function possessive(Quantified $quantified, string $repeat, int $number): array
    {
        $this->atomic = true;

        // not a++: before 3.11.5 Python runs past the end of one inside another, and before 3.12.8 it loses the
        // group in (a|b)++
        return ['(?>' . $repeat . ')', true];
    }

    protected function maybe(Quantified $quantified, string $assertion, array $set): array
    {
        if ($quantified->max === 0 || !Walker::any($quantified->node, static fn (mixed $node): bool => $node instanceof Group && $node->number !== null)) {
            return ['', true, $set];
        }

        // it may set the groups inside
        return ['(?:' . $assertion . ')?' . ($quantified->mode === Quantified::LAZY ? '?' : ''), false, $set];
    }

    protected function assertion(Assertion $assertion, Options $options): string
    {
        $multiline = str_contains($options->current, 'm');

        return match ($assertion->text) {
            // after a line break, but not after the one that ends the subject
            '^' => $multiline ? '(?:^|(?<=\\n)(?!\\Z))' : '^',
            '$' => match (true) {
                $multiline => '(?m:$)',
                str_contains($this->regex->modifiers, 'D') => '\\Z',
                // as in PCRE, before a final line break too
                default => '$',
            },
            '\\A' => '^',
            '\\z' => '\\Z',
            '\\Z' => '$',
            '\\b' => $this->boundary(true, $options),
            '\\B' => $this->boundary(false, $options),
            default => parent::assertion($assertion, $options),
        };
    }

    protected function boundary(bool $positive, Options $options): string
    {
        $word = $this->utf ? CodePoints::of('\\w', true, self::caseless($options) ? 'i' : '', $this->ucp) : [];

        $boundary = match (true) {
            $word === PythonNotation::sets()['\\w'] => '\\b',
            $word === [] || CodePoints::highest($word) < 0x80 => '(?a:\\b)',
            default => null,
        };

        if ($boundary === null) {
            return parent::boundary($positive, $options);
        }

        // before Python 3.14 \B does not match an empty string
        return $positive ? $boundary : '(?!' . $boundary . ')';
    }

    protected function group(Group $group, Options $options, array $set): array
    {
        if ($group->kind !== Group::LOOKBEHIND && $group->kind !== Group::NEGATIVE_LOOKBEHIND) {
            $result = parent::group($group, $options, $set);

            if ($group->kind === Group::CAPTURING && $group->number !== null) {
                $this->closed[$group->number] = true;
            }

            return $result;
        }

        $widths = [];

        foreach ($group->body->branches as $branch) {
            if ($branch->getMinLength() !== $branch->getMaxLength()) {
                return [$this->issue($group, IssueKind::Lookbehind, 'a lookbehind of more than one width: Python takes one width only'), true, $set];
            }

            $widths[] = $branch->getMinLength();
        }

        if (count(array_unique($widths)) === 1) {
            return parent::group($group, $options, $set);
        }

        // branches of different widths: a lookbehind each
        $inner = clone $options;
        $after = null;
        $texts = [];
        ++$this->lookbehinds;

        foreach ($group->body->branches as $branch) {
            [$text, $branchSet] = $this->sequence($branch, $inner, $set);
            $texts[] = ($group->kind === Group::LOOKBEHIND ? '(?<=' : '(?<!') . $text . ')';
            $after = $after === null ? $branchSet : array_intersect_key($after, $branchSet);
        }

        --$this->lookbehinds;

        return $group->kind === Group::LOOKBEHIND
            // in a lookahead, which is atomic as a lookbehind is: the first branch that matches is the only one
            ? ['(?=' . implode('|', $texts) . ')', true, $after]
            : [implode('', $texts), false, $set];
    }

    protected function conditional(Conditional $conditional, Options $options, array $set): array
    {
        $condition = $conditional->condition;
        $branches = $conditional->body->branches;

        if ($condition instanceof Group) {
            // the condition is written twice, so it can hold no group
            if ($conditional->callout !== null || !in_array($condition->kind, [Group::LOOKAHEAD, Group::NEGATIVE_LOOKAHEAD, Group::LOOKBEHIND, Group::NEGATIVE_LOOKBEHIND], true)
                || Walker::any($condition, static fn (mixed $node): bool => $node instanceof Group && $node->number !== null)) {
                return parent::conditional($conditional, $options, $set);
            }

            $opposite = new Group(match ($condition->kind) {
                Group::LOOKAHEAD => Group::NEGATIVE_LOOKAHEAD,
                Group::NEGATIVE_LOOKAHEAD => Group::LOOKAHEAD,
                Group::LOOKBEHIND => Group::NEGATIVE_LOOKBEHIND,
                default => Group::LOOKBEHIND,
            }, $condition->body);
            $found = count($this->issues);
            [$yes] = $this->node($condition, $options, $set);

            if (count($this->issues) > $found) {
                return ['', true, $set];
            }

            [$no] = $this->node($opposite, $options, $set);
        } else {
            $number = is_int($condition) ? $condition : array_search($condition, $this->tree->groups, true);

            if ($number === false || $condition === 'DEFINE' || is_string($condition) && preg_match('{^(?:R\\d*$|R&|VERSION)}', $condition) === 1 && !in_array($condition, $this->tree->groups, true)) {
                return parent::conditional($conditional, $options, $set);
            }

            if (!isset($this->numbers[$number])) {
                return [$this->issue($conditional, IssueKind::Conditional, 'a condition on a group that comes later, which Python does not take'), true, $set];
            }

            $yes = null;
            $no = '';
        }

        $inner = clone $options;
        [$then, $after] = $this->sequence($branches[0], $inner, $set);
        [$else, $afterElse] = isset($branches[1]) ? $this->sequence($branches[1], $inner, $set) : ['', $set];
        $after = array_intersect_key($after, $afterElse);

        return $yes === null
            ? ['(?(' . $this->numbers[$number] . ')' . $then . ($else === '' ? '' : '|' . $else) . ')', true, $after]
            : ['(?:' . $yes . $then . '|' . $no . $else . ')', true, $after];
    }

    protected function backreference(Backreference $backreference, Options $options, array $set): string
    {
        $group = $backreference->group;
        $number = is_int($group) ? $group : array_search($group, $this->tree->groups, true);

        if ($number !== false && self::caseless($options) && !$this->uncased($number)) {
            return $this->issue($backreference, IssueKind::CaselessBackreference, 'under i Python compares some letters otherwise than PCRE: ſ and s');
        }

        // Python fails a backreference to a group not set, as PCRE does
        if ($number === false || !isset($this->closed[$number])) {
            return $this->issue($backreference, IssueKind::Backreference, 'the group comes later or has not ended here, which Python does not take');
        }

        if ($this->lookbehinds > 0) {
            return $this->issue($backreference, IssueKind::Lookbehind, 'a backreference inside a lookbehind has no width Python knows');
        }

        return is_int($group) ? '\\' . $this->numbers[$number] : '(?P=' . $group . ')';
    }
}
