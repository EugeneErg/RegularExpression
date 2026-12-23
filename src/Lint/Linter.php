<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

use EugeneErg\RegularExpression\Lint\Rules\AnchoredBranches;
use EugeneErg\RegularExpression\Lint\Rules\Anchors;
use EugeneErg\RegularExpression\Lint\Rules\Backreferences;
use EugeneErg\RegularExpression\Lint\Rules\CharacterBranches;
use EugeneErg\RegularExpression\Lint\Rules\CharacterClasses;
use EugeneErg\RegularExpression\Lint\Rules\DollarNewline;
use EugeneErg\RegularExpression\Lint\Rules\DotOrNewline;
use EugeneErg\RegularExpression\Lint\Rules\DuplicateBranches;
use EugeneErg\RegularExpression\Lint\Rules\EmptyBranch;
use EugeneErg\RegularExpression\Lint\Rules\EmptyCapture;
use EugeneErg\RegularExpression\Lint\Rules\Graphemes;
use EugeneErg\RegularExpression\Lint\Rules\MisreadNumbers;
use EugeneErg\RegularExpression\Lint\Rules\MultibyteWithoutU;
use EugeneErg\RegularExpression\Lint\Rules\Neighbours;
use EugeneErg\RegularExpression\Lint\Rules\PcreVersions;
use EugeneErg\RegularExpression\Lint\Rules\PhpVersions;
use EugeneErg\RegularExpression\Lint\Rules\PlainGroup;
use EugeneErg\RegularExpression\Lint\Rules\Proofs;
use EugeneErg\RegularExpression\Lint\Rules\Quantifiers;
use EugeneErg\RegularExpression\Lint\Rules\ReDoS;
use EugeneErg\RegularExpression\Lint\Rules\RedundantOptions;
use EugeneErg\RegularExpression\Lint\Rules\RepeatedRuns;
use EugeneErg\RegularExpression\Lint\Rules\SourceText;
use EugeneErg\RegularExpression\Lint\Rules\SpacesInARow;
use EugeneErg\RegularExpression\Lint\Rules\SuspiciousRanges;
use EugeneErg\RegularExpression\Lint\Rules\UnescapedDots;
use EugeneErg\RegularExpression\Lint\Rules\UnreachableBranches;
use EugeneErg\RegularExpression\Lint\Rules\UnusedModifiers;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Context;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Visitor;
use EugeneErg\RegularExpression\Syntax\Walker;

use function array_diff;
use function array_values;
use function in_array;
use function str_contains;

/**
 * Finds the parts of a pattern that are most likely mistakes, and those that can be written
 * plainer, by its rules. A rule reports only what it is sure of: when it cannot tell, it says
 * nothing.
 *
 *     Linter::default()->lint($regex);                                // the rules of the library
 *     Linter::default()->without('class.single', 'redos')->lint($regex);
 *     Linter::default()->with(new MyRule())->lint($regex);            // a rule of your own
 */
final class Linter implements Visitor
{
    /**
     * @var list<Rule>
     */
    private array $rules;

    /**
     * @var list<string> the codes not reported
     */
    private array $without = [];

    /**
     * @var list<Finding>
     */
    private array $findings = [];

    private Scope|null $scope = null;

    /**
     * @var list<Rule> the rules of the run: those with a code not left out
     */
    private array $running = [];

    public function __construct(Rule ...$rules)
    {
        $this->rules = array_values($rules);
    }

    /**
     * The linter with the rules of the library.
     */
    public static function default(): self
    {
        return new self(...self::rules());
    }

    /**
     * The rules of the library, in the order they report in.
     *
     * @return list<Rule>
     */
    public static function rules(): array
    {
        return [
            new Neighbours(),
            new AnchoredBranches(),
            new DuplicateBranches(),
            new CharacterBranches(),
            new DotOrNewline(),
            new EmptyBranch(),
            new UnreachableBranches(),
            new RepeatedRuns(),
            new MultibyteWithoutU(),
            new PlainGroup(),
            new RedundantOptions(),
            new EmptyCapture(),
            new Quantifiers(),
            new SuspiciousRanges(),
            new MisreadNumbers(),
            new SpacesInARow(),
            new UnescapedDots(),
            new CharacterClasses(),
            new Anchors(),
            new Backreferences(),
            new UnusedModifiers(),
            new SourceText(),
            new DollarNewline(),
            new Graphemes(),
            new PcreVersions(),
            new Proofs(),
            new ReDoS(),
        ];
    }

    /**
     * The linter with these rules too, after its own.
     */
    public function with(Rule ...$rules): self
    {
        $linter = clone $this;
        $linter->rules = [...$this->rules, ...array_values($rules)];

        return $linter;
    }

    /**
     * The linter for a project that runs on these versions of PHP: it tells what of a pattern some of them
     * refuse or read otherwise, and not of a change between versions that are not among them.
     */
    public function forPhp(PhpRange $range): self
    {
        $linter = $this->with(new PhpVersions($range));

        return $range->crosses('10.43') ? $linter : $linter->without('pcre.meaningChanges');
    }

    /**
     * The linter without findings of these codes; a rule all of whose codes are left out is not run.
     */
    public function without(string ...$codes): self
    {
        $linter = clone $this;
        $linter->without = [...$this->without, ...array_values($codes)];

        return $linter;
    }

    /**
     * @param float $reDoSSeconds how long the ReDoS rule may search, at most; 0 leaves it out
     *
     * @return list<Finding>
     *
     * @throws RegularExpressionException
     */
    public function lint(RegularExpression $regex, float $reDoSSeconds = 1.0): array
    {
        $tree = $regex->syntaxTree();
        $newlines = false;

        foreach ($tree->options as $option) {
            $newlines = $newlines || in_array($option->name, ['CR', 'LF', 'CRLF', 'ANYCRLF', 'ANY', 'NUL'], true);
        }

        $names = [];

        foreach ($tree->groups as $number => $name) {
            if ($name !== null) {
                $names[$name][] = $number;
            }
        }

        $this->findings = [];
        $this->scope = $scope = new Scope(
            $regex,
            $tree,
            $regex->isUtf(),
            str_contains($regex->modifiers, 'D'),
            $newlines,
            Walker::any($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Conditional),
            Facts::calls($tree->body),
            $names,
            $reDoSSeconds,
        );

        $this->running = $this->running();
        Walker::walk($tree, $this, $regex->modifiers);
        $check = new Check(new Context(), $scope, $this->report(...));

        foreach ($this->running as $rule) {
            if ($rule instanceof PatternRule) {
                $rule->checkPattern($check);
            }
        }

        $findings = array_map(static fn (Finding $finding): Finding => $finding->asWrittenIn($regex->pattern, $scope->utf), $this->findings);
        $this->findings = [];
        $this->scope = null;

        return $findings;
    }

    /**
     * @internal the walk: each node rule on each node
     */
    public function enter(SyntaxNode $node, Context $context): void
    {
        if ($this->scope === null) {
            return;
        }

        $check = new Check($context, $this->scope, $this->report(...), $node);

        foreach ($this->running as $rule) {
            if ($rule instanceof NodeRule) {
                $rule->checkNode($node, $check);
            }
        }
    }

    /**
     * @internal a group is matched once it closes: a reference to it before that finds it unset
     */
    public function leave(SyntaxNode $node, Context $context): void
    {
        if ($this->scope !== null && $node instanceof Group && $node->kind === Group::CAPTURING && $node->number !== null) {
            $this->scope->opened[$node->number] = true;
        }
    }

    /**
     * @return list<Rule>
     */
    private function running(): array
    {
        $running = [];

        foreach ($this->rules as $rule) {
            if (array_diff($rule->codes(), $this->without) !== []) {
                $running[] = $rule;
            }
        }

        return $running;
    }

    private function report(Finding $finding): void
    {
        if ($this->scope !== null) {
            $this->scope->found[] = $finding;
        }

        if (!in_array($finding->rule, $this->without, true)) {
            $this->findings[] = $finding;
        }
    }
}
