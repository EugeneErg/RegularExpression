<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;

use function array_map;
use function count;
use function implode;
use function in_array;
use function sprintf;

/**
 * Classes written longer than they need: [a-a], [a|b], [aa], [a], [0-9].
 */
final class CharacterClasses implements NodeRule
{
    public function codes(): array
    {
        return ['class.singleRange', 'class.alternation', 'class.duplicate', 'class.single', 'class.digits'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof CharacterClass) {
            $this->characterClass($node, $check);
        }
    }

    private function characterClass(CharacterClass $class, Check $check): void
    {
        foreach ($class->items as $item) {
            if ($item instanceof Range && $item->from->codePoint === $item->to->codePoint) {
                $check->report('class.singleRange', Finding::INFO, 'a range of one character is the character', $item->toClassString(), $item->from->toClassString());
            }
        }

        if (!$this->barInClass($class, $check)) {
            $this->duplicateMembers($class, $check);
        }

        if ($class->negative || count($class->items) !== 1) {
            return;
        }

        $item = $class->items[0];

        if ($item instanceof Literal || $item instanceof UnicodeProperty
            || ($item instanceof CharacterType && in_array($item->type, Facts::CLASS_TYPES, true))) {
            $check->report('class.single', Finding::INFO, 'a class of one member is the member itself', (string) $class, (string) $item);
        } elseif (!$check->scope->utf && $item instanceof Range && $item->from->codePoint === 0x30 && $item->to->codePoint === 0x39) {
            $check->report('class.digits', Finding::INFO, '[0-9] is \\d without the u modifier', (string) $class, '\\d');
        }
    }

    /**
     * [jpg|png]: one character, | among them.
     */
    private function barInClass(CharacterClass $class, Check $check): bool
    {
        if ($class->negative) {
            return false;
        }

        $items = $class->items;
        $words = [''];

        foreach ($items as $index => $item) {
            if (!$item instanceof Literal) {
                return false;
            }

            if ($item->codePoint !== 0x7C) {
                $words[count($words) - 1] .= $item->value();

                continue;
            }

            $before = $items[$index - 1] ?? null;
            $after = $items[$index + 1] ?? null;

            if (!$before instanceof Literal || !$after instanceof Literal
                || !Facts::isAlphanumeric($before->codePoint) || !Facts::isAlphanumeric($after->codePoint)) {
                return false;
            }

            $words[] = '';
        }

        if (count($words) < 2) {
            return false;
        }

        $check->report(
            'class.alternation',
            Finding::WARNING,
            '| in a class is a character like any other: the class matches one character, not one of the words',
            (string) $class,
            '(?:' . implode('|', array_map(RegularExpression::quote(...), $words)) . ')',
        );

        return true;
    }

    /**
     * [a-za], [\d0-9]: a member the others already match.
     */
    private function duplicateMembers(CharacterClass $class, Check $check): void
    {
        [$kept, $removed] = Facts::withoutDuplicates($class, $check->context->has('i'));

        if ($removed === []) {
            return;
        }

        $check->report(
            'class.duplicate',
            Finding::INFO,
            sprintf('the class matches %s through its other members already', implode(', ', $removed)),
            (string) $class,
            (string) $kept,
        );
    }
}
