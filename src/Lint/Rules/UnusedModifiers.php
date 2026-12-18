<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Walker;

use function in_array;
use function preg_match;
use function sprintf;
use function str_contains;

/**
 * Modifiers that change nothing in the pattern.
 */
final class UnusedModifiers implements PatternRule
{
    public function codes(): array
    {
        return ['modifier.unused'];
    }

    public function checkPattern(Check $check): void
    {
        $this->unusedModifiers($check->scope->regex, $check->scope->tree, $check);
    }

    private function unusedModifiers(RegularExpression $regex, Pattern $tree, Check $check): void
    {
        $text = (string) $tree;
        $used = [
            'i' => Facts::hasCase($tree->body, $check->scope->utf),
            's' => Walker::any($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof CharacterType && $node->type === CharacterType::DOT),
            'm' => Walker::any($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Assertion && in_array($node->text, ['^', '$'], true)),
            'D' => !str_contains($regex->modifiers, 'm') && Walker::any($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Assertion && $node->text === '$'),
            'U' => Walker::any($tree->body, static fn (SyntaxNode|ClassItem $node): bool => $node instanceof Quantified),
        ];

        foreach ($used as $modifier => $isUsed) {
            // (?-i) and the like: the modifier is about more than the tree shows
            if ($isUsed || !str_contains($regex->modifiers, $modifier) || preg_match('{\\(\\?[\\w^-]*' . $modifier . '}', $text) === 1) {
                continue;
            }

            $check->report(
                'modifier.unused',
                Finding::INFO,
                sprintf('the %s modifier changes nothing in this pattern', $modifier),
                $modifier,
                '',
            );
        }
    }
}
