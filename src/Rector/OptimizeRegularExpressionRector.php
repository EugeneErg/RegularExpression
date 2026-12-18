<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Rector;

use ArgumentCountError;
use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use Rector\Rector\AbstractRector;

use function count;

/**
 * Writes the patterns written in the code as optimize() would: [0-9][0-9][0-9][0-9] becomes \d{4},
 * (?:a|b) becomes [ab]. Only a rewrite that PCRE matches the same on is made, see optimize().
 * Patterns given as literal strings to preg_* and to this library are rewritten; those built from
 * variables or constants are left alone.
 */
final class OptimizeRegularExpressionRector extends AbstractRector
{
    private const FUNCTIONS = ['preg_match', 'preg_match_all', 'preg_replace', 'preg_replace_callback', 'preg_split', 'preg_grep', 'preg_filter'];

    /**
     * @param callable(): RegularExpression $make
     */
    private static function optimized(callable $make): RegularExpression|null
    {
        try {
            $optimization = Optimizer::default()->optimize($make());
        } catch (RegularExpressionException|ArgumentCountError) {
            return null;
        }

        return $optimization->changed() ? $optimization->optimized : null;
    }

    public function getNodeTypes(): array
    {
        return [FuncCall::class, StaticCall::class, New_::class];
    }

    public function refactor(Node $node): Node|null
    {
        if ($node instanceof FuncCall || $node instanceof StaticCall) {
            $isPattern = $node instanceof FuncCall
                ? $this->isNames($node, self::FUNCTIONS)
                : $this->isName($node->class, RegularExpression::class) && $this->isName($node->name, 'fromPattern');
            $pattern = $isPattern && !$node->isFirstClassCallable() ? ($node->getArgs()[0]->value ?? null) : null;

            if (!$pattern instanceof String_) {
                return null;
            }

            $optimized = self::optimized(static fn (): RegularExpression => RegularExpression::fromPattern($pattern->value));

            if ($optimized === null) {
                return null;
            }

            $node->getArgs()[0]->value = new String_((string) $optimized);

            return $node;
        }

        return $node instanceof New_ ? $this->construction($node) : null;
    }

    /**
     * new RegularExpression('[0-9]+', 'i'): the pattern and the modifiers apart.
     */
    private function construction(New_ $new): New_|null
    {
        $args = $new->getArgs();

        if (!$this->isName($new->class, RegularExpression::class) || $args === []) {
            return null;
        }

        $strings = [];

        foreach ($args as $arg) {
            if (!$arg->value instanceof String_ || $arg->name !== null || $arg->unpack) {
                return null;
            }

            $strings[] = $arg->value->value;
        }

        $optimized = self::optimized(static fn (): RegularExpression => new RegularExpression(...$strings));

        if ($optimized === null) {
            return null;
        }

        $args[0]->value = new String_($optimized->pattern);

        if (count($args) > 1) {
            $args[1]->value = new String_($optimized->modifiers);
        }

        if (count($args) > 2) {
            $args[2]->value = new String_($optimized->openDelimiter);
        }

        return $new;
    }
}
