<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\Checks;
use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function array_map;

/**
 * What the linter finds in a pattern of constant strings: errors and likely mistakes, and with the
 * parameter regularExpression.lintSimplifications: true what can be written plainer. Off with
 * regularExpression.lint: false. ReDoS is the ReDoS rule's.
 *
 * @implements Rule<Expr>
 */
final class LintRule implements Rule
{
    /**
     * @var array<string, list<IdentifierRuleError>> the errors for each pattern linted
     */
    private array $found = [];

    private Checks $checks;

    /**
     * @param list<string> $without the codes of the findings not reported
     * @param string|null $php the PHP versions the project runs on: ">=8.1"
     */
    public function __construct(private readonly bool $enabled = true, bool $simplifications = false, array $without = [], string|null $php = null)
    {
        $this->checks = new Checks(simplifications: $simplifications, without: $without, php: $php);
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

        return $this->found[(string) $regex] ??= array_map(
            static fn (array $report): IdentifierRuleError => RuleErrorBuilder::message($report[0])->identifier('regularExpression.lint.' . $report[1])->build(),
            $this->checks->lint($regex),
        );
    }
}
