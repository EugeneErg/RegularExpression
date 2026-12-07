<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\Groups;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function count;
use function in_array;
use function is_int;
use function is_string;

/**
 * group('naem') of a match of a known pattern without such a group: always null, most likely a typo.
 *
 * @implements Rule<MethodCall>
 */
final class UnknownGroupRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || !in_array($node->name->toLowerString(), ['group', 'capture', 'has'], true)) {
            return [];
        }

        $type = $scope->getType($node->var);
        $arg = $node->getArgs()[0] ?? null;

        if (!$type instanceof MatchResultType || $arg === null) {
            return [];
        }

        $values = $scope->getType($arg->value)->getConstantScalarValues();

        if (count($values) !== 1 || !is_int($values[0]) && !is_string($values[0])) {
            return [];
        }

        $message = Groups::unknown($type->source, $values[0]);

        return $message === null ? [] : [RuleErrorBuilder::message($message)->identifier('regularExpression.unknownGroup')->build()];
    }
}
