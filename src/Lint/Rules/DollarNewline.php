<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;

use function count;
use function end;
use function in_array;
use function str_contains;

/**
 * $ at the end without D: it matches before a final newline too.
 */
final class DollarNewline implements PatternRule
{
    public function codes(): array
    {
        return ['anchor.dollarNewline'];
    }

    public function checkPattern(Check $check): void
    {
        $this->dollarNewline($check->scope->regex, $check->scope->tree, $check);
    }

    /**
     * ^…$ for checking input: $ lets a line break through at the end.
     */
    private function dollarNewline(RegularExpression $regex, Pattern $tree, Check $check): void
    {
        $branches = $tree->body->branches;

        if (count($branches) !== 1 || $check->scope->dollarEndOnly || str_contains($regex->modifiers, 'm') || $check->scope->newlines) {
            return;
        }

        $items = $branches[0]->items;
        $first = $items[0] ?? null;
        $last = $items[count($items) - 1] ?? null;

        if ($first instanceof Assertion && in_array($first->text, ['^', '\\A'], true) && $last instanceof Assertion && $last->text === '$') {
            $check->report(
                'anchor.dollarNewline',
                Finding::INFO,
                '$ at the end also matches before a final line break: "abc\\n" passes a check of "abc"; \\z or the D modifier does not let it through',
                '$',
                '\\z',
            );
        }
    }
}
