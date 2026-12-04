<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\Analysis\Finding;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

use function in_array;
use function preg_replace;
use function sprintf;

/**
 * The patterns of Laravel and Symfony kept in strings, checked as the patterns of this library are:
 * whether they compile, what the linter finds in them, ReDoS. Off with regularExpression.frameworks: false.
 *
 * @implements Rule<Node>
 */
final class FrameworkPatternRule implements Rule
{
    /**
     * the rules a part of a route's pattern has no say in: its modifiers and anchors are the router's.
     */
    private const NOT_FOR_FRAGMENTS = ['modifier.unused', 'anchor.dollarNewline'];

    /**
     * @var array<string, list<array{string, string}>> messages and identifiers for each pattern checked
     */
    private array $checked = [];

    public function __construct(
        private readonly bool $enabled = true,
        private readonly bool $lint = true,
        private readonly bool $simplifications = false,
        private readonly bool $reDoS = true,
        private readonly float $reDoSSeconds = 1.0,
    ) {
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

        foreach (FrameworkPatterns::of($node, $scope) as $pattern) {
            foreach ($this->check($pattern) as [$message, $identifier]) {
                $error = RuleErrorBuilder::message(sprintf('%s %s: %s', $pattern->where, $pattern->source, $message))->identifier($identifier);
                $errors[] = ($pattern->line === null ? $error : $error->line($pattern->line))->build();
            }
        }

        return $errors;
    }

    /**
     * @return list<array{string, string}>
     */
    private function check(FrameworkPattern $pattern): array
    {
        $key = ($pattern->fragment ? 'f' : 'p') . ($pattern->note === null ? '' : 'n') . $pattern->source;

        if (isset($this->checked[$key])) {
            return $this->checked[$key];
        }

        try {
            // a route's part is compiled by Symfony's router as {^…(?P<name>part)…$}sDu, its ^ and $ taken off;
            // it is checked anchored, as the route anchors it
            $regex = $pattern->fragment
                ? new RegularExpression('^(?:' . preg_replace(['{^(?:\\^|\\\\A)}', '{(?<!\\\\)(?:\\$|\\\\[zZ])$}'], '', $pattern->source) . ')$', 'sDu', '#')
                : RegularExpression::fromPattern($pattern->source);
        } catch (RegularExpressionException $exception) {
            // an offset in the route's pattern is not one in the part
            $message = $pattern->note ?? 'invalid regular expression: ' . preg_replace(['{^preg_match\\(\\): }', $pattern->fragment ? '{ at offset \\d+$}' : '{(?!)}'], '', $exception->getMessage());

            return $this->checked[$key] = [[$message . '.', 'regularExpression.framework.invalid']];
        }

        $found = [];

        foreach ($regex->lint($this->reDoS ? $this->reDoSSeconds : 0) as $finding) {
            // the route's own ^(?:…)$ around a part is not the part's
            if (!$this->lint && $finding->rule !== 'redos'
                || $pattern->fragment && $finding->rule === 'group.redundant' && $finding->part === (string) $regex->syntaxTree()->body->branches[0]->items[1]
                || $finding->severity === Finding::INFO && !$this->simplifications
                || $pattern->fragment && in_array($finding->rule, self::NOT_FOR_FRAGMENTS, true)) {
                continue;
            }

            $message = sprintf('%s, at %s.', $finding->message, $finding->part);

            if ($finding->fix !== null) {
                $message .= $finding->fix === '' ? ' It can be left out.' : sprintf(' Write %s instead.', $finding->fix);
            }

            $found[] = [$message, 'regularExpression.framework.' . $finding->rule];
        }

        return $this->checked[$key] = $found;
    }
}
