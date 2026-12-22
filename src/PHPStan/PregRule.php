<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\Checks;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The patterns of preg_*() calls: what the linter finds in them, ReDoS, and references in a replacement
 * to groups the pattern does not have. A pattern that does not compile is PHPStan's own regexp.pattern.
 * Off with regularExpression.preg: false.
 *
 * @implements Rule<FuncCall>
 */
final readonly class PregRule implements Rule
{
    private Checks $checks;

    /**
     * @param list<string> $without the codes of the findings not reported
     * @param string|null $php the PHP versions the project runs on: ">=8.1"
     */
    public function __construct(
        private bool $enabled = true,
        bool $lint = true,
        bool $simplifications = false,
        bool $reDoS = true,
        float $reDoSSeconds = 1.0,
        array $without = [],
        string|null $php = null,
    ) {
        $this->checks = new Checks($lint, $simplifications, $reDoS, $reDoSSeconds, $without, $php);
    }

    public function getNodeType(): string
    {
        return FuncCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $errors = [];

        foreach ($this->enabled ? $this->checks->preg($node, new ScopeValues($scope)) : [] as [$message, $kind]) {
            if ($kind !== 'invalid') {
                $errors[] = RuleErrorBuilder::message($message)->identifier('regularExpression.preg.' . $kind)->build();
            }
        }

        return $errors;
    }
}
