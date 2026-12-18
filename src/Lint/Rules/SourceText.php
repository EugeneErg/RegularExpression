<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Walker;
use EugeneErg\RegularExpression\Text\Utf8;

use function array_unique;
use function preg_match;
use function preg_match_all;
use function sprintf;
use function str_contains;

/**
 * What only the text of the pattern shows: invisible characters, octal escapes, \p without u.
 */
final class SourceText implements PatternRule
{
    public function codes(): array
    {
        return ['class.octalReference', 'literal.invisible', 'modifier.unused', 'unicode.propertyWithoutU'];
    }

    public function checkPattern(Check $check): void
    {
        $this->sourceRules($check->scope->regex, $check->scope->tree, $check);
    }

    /**
     * Rules about how the pattern is written, not what it means.
     */
    private function sourceRules(RegularExpression $regex, Pattern $tree, Check $check): void
    {
        $source = $regex->pattern;

        // \1 in a class: a character, not a reference
        if (preg_match('{(?<!\\\\)(?:\\\\\\\\)*\\[(?:[^\\]\\\\]|\\\\.)*?(\\\\[1-7])(?![0-9])}', $source, $match) === 1) {
            $check->report(
                'class.octalReference',
                Finding::WARNING,
                sprintf('%s in a class is the character with code %s, not a reference to a group: references do not work in a class', $match[1], $match[1][1]),
                $match[1],
            );
        }

        // characters that cannot be seen
        if (preg_match_all('{(?![ \\t\\n\\r])[' . Facts::INVISIBLE . ']}u', $source, $found) > 0) {
            foreach (array_unique($found[0]) as $char) {
                $code = sprintf('\\x{%x}', Utf8::ord($char));
                $check->report('literal.invisible', Finding::INFO, sprintf('a character that cannot be seen, %s, written as it is', $code), $code, $code);
            }
        }

        if (str_contains($regex->modifiers, 'x') && preg_match('{[\\s#]}', $source) !== 1) {
            $check->report('modifier.unused', Finding::INFO, 'the x modifier changes nothing in this pattern', 'x', '');
        }

        if (!$check->scope->utf) {
            $property = null;
            Walker::any($tree->body, static function (SyntaxNode|ClassItem $node) use (&$property): bool {
                if ($node instanceof UnicodeProperty) {
                    $property ??= $node;

                    return true;
                }

                return false;
            });

            if ($property !== null) {
                $check->report(
                    'unicode.propertyWithoutU',
                    Finding::WARNING,
                    'a Unicode property without the u modifier reads bytes: é is two bytes, and neither is a letter',
                    (string) $property,
                );
            }
        }
    }
}
