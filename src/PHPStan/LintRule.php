<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Analysis\Finding;
use EugeneErg\RegularExpression\RegularExpression;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function sprintf;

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

    public function __construct(private readonly bool $enabled = true, private readonly bool $simplifications = false)
    {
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

        $source = (string) $regex;

        if (!isset($this->found[$source])) {
            $this->found[$source] = [];

            foreach ($regex->lint(0) as $finding) {
                if ($finding->severity === Finding::INFO && !$this->simplifications) {
                    continue;
                }

                $message = sprintf('%s: %s, at %s.', $source, $finding->message, $finding->part);

                if ($finding->fix !== null) {
                    $message .= $finding->fix === '' ? ' It can be left out.' : sprintf(' Write %s instead.', $finding->fix);
                }

                $this->found[$source][] = RuleErrorBuilder::message($message)->identifier('regularExpression.lint.' . $finding->rule)->build();
            }
        }

        return $this->found[$source];
    }
}
