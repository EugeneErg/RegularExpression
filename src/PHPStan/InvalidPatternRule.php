<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A pattern of constant strings that does not compile is an error at analysis, not at run time.
 *
 * @implements Rule<Expr>
 */
final class InvalidPatternRule implements Rule
{
    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $regex = Patterns::of($node, $scope);

        if (!$regex instanceof RegularExpressionException) {
            return [];
        }

        return [
            RuleErrorBuilder::message('Invalid regular expression: ' . preg_replace('{^preg_match\\(\\): }', '', $regex->getMessage()) . '.')
                ->identifier('regularExpression.invalid')
                ->build(),
        ];
    }
}
