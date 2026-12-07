<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm;

use PhpParser\Node\Stmt\Property;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;

/**
 * The attributes of a class and of its properties: the patterns Symfony keeps there.
 *
 * @internal
 */
final class ClassHooks implements AfterClassLikeAnalysisInterface
{
    public static function afterStatementAnalysis(AfterClassLikeAnalysisEvent $event): bool|null
    {
        $class = $event->getStmt();
        $groups = $class->attrGroups;

        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Property) {
                $groups = [...$groups, ...$stmt->attrGroups];
            }
        }

        Hooks::attributes($groups, $event->getStatementsSource());

        return null;
    }
}
