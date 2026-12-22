<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Transpile;

use EugeneErg\RegularExpression\Ecma262\CodePoints;
use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\IssueKind;
use EugeneErg\RegularExpression\Ecma262\Writer;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Syntax\Options;
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_reverse;
use function count;
use function in_array;
use function max;
use function preg_match;
use function preg_replace;
use function sprintf;
use function str_contains;

/**
 * A pattern for the engines without backtracking, Go's regexp and Rust's regex: no lookarounds, no
 * backreferences, nothing atomic. What is atomic is written as if it were not, and stands in
 * $relaxed: that it matches the same is for the caller to prove, with the model — the pattern Go and
 * Rust read, written for PCRE.
 *
 * @internal
 */
final class LinearWriter extends Writer
{
    protected const bool EMULATES_ATOMIC = false;

    /**
     * the most repeats Go takes, those of a repeat inside a repeat multiplied.
     */
    private const GO_REPEATS = 1000;

    /**
     * @var list<Issue> what is written otherwise, as the issues they are unless the pattern is proven the same
     */
    public array $relaxed = [];

    /**
     * a $ at the end takes the final line break it lets through.
     */
    public bool $takesLineBreak = false;

    /**
     * the most a part of the pattern is repeated, the repeats around it multiplied.
     */
    public int $most = 1;

    /**
     * @var array<int, true> by the position of the $ in the pattern: nothing follows it
     */
    private array $last = [];

    private int $repeats = 1;

    /**
     * @param Dialect|null $dialect Go or Rust; null: the model for PCRE
     */
    public function __construct(RegularExpression $regex, private readonly Dialect|null $dialect)
    {
        parent::__construct($regex, true, new LinearNotation($dialect));
        $this->findLast($this->tree->body);
    }

    protected function language(): string
    {
        return $this->dialect === Dialect::Go ? 'Go' : 'Rust';
    }

    protected function open(Group $group): string
    {
        if ($group->name !== null && $this->dialect === Dialect::Go && preg_match('{^\\w+$}', $group->name) !== 1) {
            return $this->issue($group, IssueKind::GroupName, 'Go takes group names of ASCII letters, digits and _ only') . '(';
        }

        return $group->name === null ? '(' : '(?P<' . $group->name . '>';
    }

    protected function atomic(Group $group, string $body, int $number): array
    {
        $this->relax($group, IssueKind::Atomic, 'has no atomic groups, and without it the pattern is not proven to match the same');

        return ['(?:' . $body . ')', true];
    }

    protected function possessive(Quantified $quantified, string $repeat, int $number): array
    {
        $this->relax($quantified, IssueKind::Atomic, 'has no possessive repeats, and with a greedy one the pattern is not proven to match the same');

        return [$repeat, false];
    }

    protected function lineBreak(CharacterType $type, string $breaks): string
    {
        $this->relax($type, IssueKind::Atomic, 'has nothing atomic, and where \\R may take the \\r of \\r\\n alone the pattern is not proven to match the same');

        return '(?:\\r\\n|' . $breaks . ')';
    }

    protected function assertion(Assertion $assertion, Options $options): string
    {
        $multiline = str_contains($options->current, 'm');

        switch ($assertion->text) {
            case '^':
                if (!$multiline) {
                    return '^';
                }

                $this->relax($assertion, IssueKind::LineBoundary, 'matches ^ under m after a final line break too, where PCRE does not');

                return $this->dialect === null ? '(?:^|(?<=\\n))' : '(?m:^)';

            case '$':
                if ($multiline) {
                    return '(?m:$)';
                }

                return str_contains($this->regex->modifiers, 'D') ? '\\z' : $this->end($assertion);

            case '\\A':
                return '^';

            case '\\z':
                return '\\z';

            case '\\Z':
                return $this->end($assertion);

            case '\\b':
            case '\\B':
                if ($this->utf && CodePoints::highest(CodePoints::of('\\w', true, self::caseless($options) ? 'i' : '', $this->ucp)) > 0x7F) {
                    return $this->issue($assertion, IssueKind::WordBoundary, $this->dialect === Dialect::Go
                        ? 'with u PCRE\'s ' . $assertion->text . ' is of Unicode words, Go\'s of ASCII ones: without u they are the same'
                        : 'with u PCRE and Rust count other characters as those of words, such as ² and accents: without u they are the same');
                }

                return $this->dialect === Dialect::Rust ? '(?-u:' . $assertion->text . ')' : $assertion->text;

            case '\\G':
            case '\\K':
                return parent::assertion($assertion, $options);

            default:
                return $this->issue($assertion, IssueKind::WordBoundary, $this->language() . ' has no ' . $assertion->text);
        }
    }

    protected function group(Group $group, Options $options, array $set): array
    {
        if ($group->isAssertion()) {
            return [$this->issue($group, IssueKind::Lookaround, $this->language() . ' has no lookarounds'), true, $set];
        }

        return parent::group($group, $options, $set);
    }

    protected function quantified(Quantified $quantified, Options $options, array $set): array
    {
        $before = $this->repeats;
        $this->repeats *= max(1, $quantified->max ?? $quantified->min);

        if ($this->dialect !== Dialect::Rust && $this->repeats > self::GO_REPEATS && max($quantified->min, $quantified->max ?? 0) > 1) {
            $this->repeats = $before;

            return [$this->issue($quantified, IssueKind::Limit, sprintf('Go repeats up to %d times, a repeat inside a repeat multiplied', self::GO_REPEATS)), true, $set];
        }

        $this->most = max($this->most, $this->repeats);
        $grouped = Walker::any($quantified->node, static fn (mixed $node): bool => $node instanceof Group && $node->number !== null);

        if ($grouped && $quantified->max !== 0 && $quantified->max !== 1 && $quantified->node->getMinLength() === 0) {
            $this->repeats = $before;

            return [$this->issue($quantified, IssueKind::EmptyRepeat, $this->language() . ' ends the repeat of a group that may match nothing before the empty round, PCRE after it: the group would hold another text'), true, $set];
        }

        $result = parent::quantified($quantified, $options, $set);
        $this->repeats = $before;

        // Rust forgets the groups of what is repeated no times
        return $grouped && $quantified->max === 0 && $this->dialect === Dialect::Rust
            ? ['(?:' . $this->notation->none() . preg_replace('{\\{0\\}\\??$}', '', $result[0]) . ')?', false, $set]
            : $result;
    }

    protected function backreference(Backreference $backreference, Options $options, array $set): string
    {
        return $this->issue($backreference, IssueKind::Backreference, $this->language() . ' has no backreferences');
    }

    protected function verb(Verb $verb): string
    {
        $written = parent::verb($verb);

        return $written === '' ? '' : $this->notation->none();
    }

    /**
     * $ without D and \Z: the end, or before the line break that ends the subject.
     */
    private function end(Assertion $assertion): string
    {
        if ($this->dialect === null) {
            return '(?=\\n?\\z)';
        }

        if (!isset($this->last[$this->place($assertion)])) {
            return $this->issue($assertion, IssueKind::LineBoundary, sprintf(
                '%s lets a final line break through, which %s can say at the end of a pattern only: write \\z, or $ with D, if it should not',
                $assertion->text,
                $this->language(),
            ));
        }

        $this->takesLineBreak = true;

        return '\\n?\\z';
    }

    private function place(SyntaxNode $node): int
    {
        return $this->tree->positions->of($node)->offset ?? -1;
    }

    private function relax(SyntaxNode $node, IssueKind $kind, string $reason): void
    {
        $issues = $this->issues;
        $this->issue($node, $kind, $this->language() . ' ' . $reason);
        $this->relaxed[] = $this->issues[count($issues)];
        $this->issues = $issues;
    }

    private function findLast(Alternation $alternation): void
    {
        foreach ($alternation->branches as $branch) {
            foreach (array_reverse($branch->items) as $item) {
                if ($item instanceof OptionSetting) {
                    continue;
                }

                if ($item instanceof Assertion) {
                    $this->last[$this->place($item)] = true;
                } elseif ($item instanceof Alternation) {
                    $this->findLast($item);
                } elseif ($item instanceof Group && in_array($item->kind, [Group::CAPTURING, Group::NON_CAPTURING], true)) {
                    $this->findLast($item->body);
                }

                break;
            }
        }
    }
}
