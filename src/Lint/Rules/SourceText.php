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
        return ['class.backspace', 'class.octalReference', 'literal.invisible', 'modifier.unused', 'unicode.codePointWithoutU', 'unicode.propertyWithoutU'];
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

        // [\b]: a backspace, not the edge of a word; alone, or among other control characters, it is meant
        if (preg_match_all('{(?<!\\\\)(?:\\\\\\\\)*\\[(?!\\^?\\\\b\\])((?:[^\\]\\\\]|\\\\.)*+)\\]}s', $source, $classes) > 0) {
            foreach ($classes[1] as $class) {
                if (preg_match('{^(?:[^\\\\]|\\\\[^b])*+\\\\b}s', $class) === 1 && preg_match('{^(?:[^\\\\]|\\\\[^aefnrtv])*+$}Ds', $class) === 1) {
                    $check->report('class.backspace', Finding::WARNING, '\\b in a class is the backspace character, not the edge of a word', '\\b', '\\x08');

                    break;
                }
            }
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

        // bytes from one to another are meant as bytes
        if (!$check->scope->utf && preg_match('{(?<![\\\\-])(?:\\\\\\\\)*(\\\\x\\{0*([89a-f][0-9a-f])\\})(?!-\\\\x)}i', $source, $match) === 1) {
            $check->report(
                'unicode.codePointWithoutU',
                Finding::WARNING,
                sprintf('without the u modifier it is the byte %s, not the character U+00%s, which is two bytes in UTF-8', strtoupper($match[2]), strtoupper($match[2])),
                $match[1],
            );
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
