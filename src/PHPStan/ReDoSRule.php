<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\Checks;
use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * A pattern of constant strings that PCRE can be made to backtrack without end on: an input that
 * proves it is in the message. Off with the parameter regularExpression.reDoS: false.
 *
 * @implements Rule<Expr>
 */
final class ReDoSRule implements Rule
{
    /**
     * @var array<string, list<string>> the messages for each pattern searched
     */
    private array $found = [];

    private Checks $checks;

    public function __construct(private readonly bool $enabled = true, float $seconds = 1.0)
    {
        $this->checks = new Checks(reDoSSeconds: $seconds);
    }

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->enabled) {
            return [];
        }

        $regex = Patterns::of($node, $scope);

        if (!$regex instanceof RegularExpression) {
            return [];
        }

        $this->found[(string) $regex] ??= array_column($this->checks->reDoS($regex), 0);

        return array_map(
            static fn (string $message) => RuleErrorBuilder::message($message)->identifier('regularExpression.reDoS')->build(),
            $this->found[(string) $regex],
        );
    }
}
