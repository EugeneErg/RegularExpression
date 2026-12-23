<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm;

use EugeneErg\RegularExpression\Integration\Checks;
use EugeneErg\RegularExpression\Integration\FrameworkPatterns;
use EugeneErg\RegularExpression\Integration\LibraryPatterns;
use EugeneErg\RegularExpression\Psalm\Issue\InvalidRegularExpression;
use EugeneErg\RegularExpression\Psalm\Issue\RegularExpressionLint;
use EugeneErg\RegularExpression\Psalm\Issue\RegularExpressionReDoS;
use EugeneErg\RegularExpression\Psalm\Issue\UnknownRegularExpressionGroup;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PhpParser\Node;
use PhpParser\Node\AttributeGroup;
use PhpParser\Node\Expr\New_;
use Psalm\CodeLocation;
use Psalm\Issue\PluginIssue;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterExpressionAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterExpressionAnalysisEvent;
use Psalm\StatementsSource;

/**
 * Every expression Psalm hands over: the patterns of this library, those given to calls, those frameworks keep.
 *
 * @internal
 */
final class Hooks implements AfterExpressionAnalysisInterface
{
    public static Checks|null $checks = null;

    public static bool $frameworks = true;

    public static bool $preg = true;

    public static function afterExpressionAnalysis(AfterExpressionAnalysisEvent $event): bool|null
    {
        $source = $event->getStatementsSource();
        $expr = $event->getExpr();
        $values = new NodeValues($source);
        $checks = self::$checks ??= new Checks();
        $regex = LibraryPatterns::of($expr, $values);

        // new RegularExpression('…'): no provider gives the type of a new, so it is set here
        if ($expr instanceof New_ && $regex instanceof RegularExpression) {
            $type = Types::regularExpression($expr, $values);

            if ($type !== null) {
                $source->getNodeTypeProvider()->setType($expr, $type);
            }
        }

        if ($regex instanceof RegularExpressionException) {
            self::report(new InvalidRegularExpression(Checks::invalid($regex), new CodeLocation($source, $expr)), $source);
        } elseif ($regex instanceof RegularExpression) {
            try {
                foreach ($checks->lint($regex) as [$message]) {
                    self::report(new RegularExpressionLint($message, new CodeLocation($source, $expr)), $source);
                }

                foreach ($checks->reDoS($regex) as [$message]) {
                    self::report(new RegularExpressionReDoS($message, new CodeLocation($source, $expr)), $source);
                }
            } catch (RegularExpressionException) {
                // compiled once, the pattern does not fail later
            }
        }

        self::frameworks($expr, $source);

        return null;
    }

    /**
     * @param array<AttributeGroup> $groups
     */
    public static function attributes(array $groups, StatementsSource $source): void
    {
        foreach ($groups as $group) {
            foreach ($group->attrs as $attribute) {
                self::frameworks($attribute, $source);
            }
        }
    }

    private static function frameworks(Node $node, StatementsSource $source): void
    {
        $checks = self::$checks ??= new Checks();
        $values = new NodeValues($source);
        $call = self::$preg ? $checks->call($node, $values) : null;

        if ($call !== null) {
            self::reportAll($checks->patterns($call, $values), $node, $source);
        }

        if (!self::$frameworks) {
            return;
        }

        foreach (FrameworkPatterns::of($node, $values) as $pattern) {
            self::reportAll($checks->framework($pattern), $node, $source);
        }
    }

    /**
     * @param list<array{string, string, string}> $found message, kind and severity
     */
    private static function reportAll(array $found, Node $node, StatementsSource $source): void
    {
        foreach ($found as [$message, $kind]) {
            $location = new CodeLocation($source, $node);
            self::report(match ($kind) {
                'invalid' => new InvalidRegularExpression($message, $location),
                'redos' => new RegularExpressionReDoS($message, $location),
                'replacement' => new UnknownRegularExpressionGroup($message, $location),
                default => new RegularExpressionLint($message, $location),
            }, $source);
        }
    }

    private static function report(PluginIssue $issue, StatementsSource $source): void
    {
        IssueBuffer::maybeAdd($issue, $source->getSuppressedIssues());
    }
}
