<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Integration\Checks;
use EugeneErg\RegularExpression\Integration\FrameworkPatterns;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * The patterns of Laravel and Symfony kept in strings, checked as the patterns of this library are:
 * whether they compile, what the linter finds in them, ReDoS. Off with regularExpression.frameworks: false.
 *
 * @implements Rule<Node>
 */
final class FrameworkPatternRule implements Rule
{
    private Checks $checks;

    /**
     * @param list<string> $without the codes of the findings not reported
     * @param string|null $php the PHP versions the project runs on: ">=8.1"
     */
    public function __construct(
        private readonly bool $enabled = true,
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
        return Node::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$this->enabled) {
            return [];
        }

        $errors = [];

        foreach (FrameworkPatterns::of($node, new ScopeValues($scope)) as $pattern) {
            foreach ($this->checks->framework($pattern) as [$message, $kind]) {
                $error = RuleErrorBuilder::message($message)->identifier('regularExpression.framework.' . $kind);
                $errors[] = ($pattern->line === null ? $error : $error->line($pattern->line))->build();
            }
        }

        return $errors;
    }
}
