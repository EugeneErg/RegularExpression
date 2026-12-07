<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Rector;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use Rector\Rector\AbstractRector;

use function chr;
use function count;
use function str_contains;
use function strlen;
use function strspn;

/**
 * A pattern that is plain text needs no regular expression:
 * preg_replace('/, /', '; ', $s) becomes str_replace(', ', '; ', $s), preg_split('/,/', $s) becomes
 * explode(',', $s), and with the i modifier on ASCII text preg_replace() becomes str_ireplace().
 * Only literal patterns without u, and only where the result cannot differ: a replacement without
 * $ or \, no limit, no flags.
 */
final class LiteralPregToStringFunctionRector extends AbstractRector
{
    private const ASCII = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F !\"#$%&'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~\x7F";

    /**
     * The text a literal pattern matches, and whether it is caseless; [null, false] for any other pattern.
     *
     * @return array{string|null, bool}
     */
    private static function text(Arg $arg): array
    {
        if (!$arg->value instanceof String_) {
            return [null, false];
        }

        try {
            $regex = RegularExpression::fromPattern($arg->value->value);
            $branches = $regex->syntaxTree()->body->branches;
        } catch (RegularExpressionException) {
            return [null, false];
        }

        // x and the like change how the pattern is read, not what it matches; u, m, s and others may
        if (count($branches) !== 1 || $branches[0]->items === [] || $regex->syntaxTree()->options !== []
            || strspn($regex->modifiers, 'ixXDS') !== strlen($regex->modifiers)) {
            return [null, false];
        }

        $text = '';

        foreach ($branches[0]->items as $item) {
            if (!$item instanceof Literal || $item->codePoint > 0xFF) {
                return [null, false];
            }

            $text .= chr($item->codePoint);
        }

        return [$text, str_contains($regex->modifiers, 'i')];
    }

    private static function noLimit(Arg $arg): bool
    {
        return $arg->value instanceof UnaryMinus && $arg->value->expr instanceof Int_ && $arg->value->expr->value === 1;
    }

    public function getNodeTypes(): array
    {
        return [FuncCall::class];
    }

    public function refactor(Node $node): Node|null
    {
        if (!$node instanceof FuncCall || $node->isFirstClassCallable()) {
            return null;
        }

        $args = $node->getArgs();

        foreach ($args as $arg) {
            if ($arg->name !== null || $arg->unpack) {
                return null;
            }
        }

        if ($this->isName($node, 'preg_split') && count($args) === 2) {
            [$text, $caseless] = self::text($args[0]);

            return $text === null || $caseless ? null : new FuncCall(new Name('explode'), [new Arg(new String_($text)), $args[1]]);
        }

        if (!$this->isName($node, 'preg_replace') || count($args) < 3 || count($args) > 5
            || !$args[1]->value instanceof String_ || str_contains($args[1]->value->value, '$') || str_contains($args[1]->value->value, '\\')
            || (isset($args[3]) && !self::noLimit($args[3]))) {
            return null;
        }

        [$text, $caseless] = self::text($args[0]);

        if ($text === null || ($caseless && strspn($text, self::ASCII) !== strlen($text))) {
            return null;
        }

        $replaced = [new Arg(new String_($text)), $args[1], $args[2]];

        // preg_replace($p, $r, $s, $limit, $count): the count is str_replace()'s fourth
        if (isset($args[4])) {
            $replaced[] = $args[4];
        }

        return new FuncCall(new Name($caseless ? 'str_ireplace' : 'str_replace'), $replaced);
    }
}
