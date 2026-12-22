<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\Checks;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The patterns given to preg_*() and to the calls of other libraries, and of the project's own named in
 * regularExpression.calls: what the linter finds in them, ReDoS, and references in a replacement to groups
 * the pattern does not have; and those that do not compile, but for preg_*(), where that is PHPStan's own
 * regexp.pattern. Off with regularExpression.preg: false.
 *
 * @implements Rule<Node>
 */
final readonly class PregRule implements Rule
{
    private Checks $checks;

    /**
     * @param list<string> $without the codes of the findings not reported
     * @param string|null $php the PHP versions the project runs on: ">=8.1"
     * @param list<string> $calls the project's own calls given a pattern
     */
    public function __construct(
        private bool $enabled = true,
        bool $lint = true,
        bool $simplifications = false,
        bool $reDoS = true,
        float $reDoSSeconds = 1.0,
        array $without = [],
        string|null $php = null,
        array $calls = [],
    ) {
        $this->checks = new Checks($lint, $simplifications, $reDoS, $reDoSSeconds, $without, $php, $calls);
    }

    public function getNodeType(): string
    {
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $values = new ScopeValues($scope);
        $call = $this->enabled ? $this->checks->call($node, $values) : null;

        if ($call === null) {
            return [];
        }

        $errors = [];

        foreach ($this->checks->patterns($call, $values) as [$message, $kind]) {
            if ($kind !== 'invalid' || !$call->native) {
                $errors[] = RuleErrorBuilder::message($message)->identifier('regularExpression.preg.' . $kind)->build();
            }
        }

        return $errors;
    }
}
