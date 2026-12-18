<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Facts;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function chr;

/**
 * é+ or [é] without the u modifier: a character of several bytes taken byte by byte.
 */
final class MultibyteWithoutU implements NodeRule
{
    public function codes(): array
    {
        return ['unicode.multibyteWithoutU'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ($node instanceof Sequence) {
            $this->multibyteRepeats($node, $check);
        } elseif ($node instanceof CharacterClass) {
            $this->multibyteClass($node, $check);
        }
    }

    /**
     * é+ without u: the + repeats the last byte.
     */
    private function multibyteRepeats(Sequence $sequence, Check $check): void
    {
        if ($check->scope->utf) {
            return;
        }

        $bytes = '';

        foreach ($sequence->items as $item) {
            if ($item instanceof Literal) {
                $bytes .= chr($item->codePoint&0xFF);

                continue;
            }

            if ($item instanceof Quantified && $item->node instanceof Literal && $item->node->codePoint >= 0x80
                && Facts::hasMultibyte($bytes . chr($item->node->codePoint&0xFF), true)) {
                $check->report(
                    'unicode.multibyteWithoutU',
                    Finding::ERROR,
                    'a character of several bytes repeated without the u modifier: only its last byte is repeated',
                    (string) $item,
                );
            }

            $bytes = '';
        }
    }

    /**
     * [é] without u: two bytes, each a member.
     */
    private function multibyteClass(CharacterClass $class, Check $check): void
    {
        if ($check->scope->utf) {
            return;
        }

        $bytes = '';

        foreach ($class->items as $item) {
            if ($item instanceof Literal) {
                $bytes .= chr($item->codePoint&0xFF);
            } elseif ($item instanceof Range) {
                $bytes .= chr($item->from->codePoint&0xFF) . '-' . chr($item->to->codePoint&0xFF);
            } else {
                $bytes .= ' ';
            }
        }

        if (Facts::hasMultibyte($bytes)) {
            $check->report(
                'unicode.multibyteWithoutU',
                Finding::ERROR,
                'a character of several bytes in a class without the u modifier: each byte is a member of its own',
                (string) $class,
            );
        }
    }
}
