<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm;

use Psalm\Plugin\EventHandler\AfterFunctionLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterFunctionLikeAnalysisEvent;

/**
 * The attributes of a function or method and of its parameters: the patterns Symfony keeps there.
 *
 * @internal
 */
final class FunctionHooks implements AfterFunctionLikeAnalysisInterface
{
    public static function afterStatementAnalysis(AfterFunctionLikeAnalysisEvent $event): bool|null
    {
        $function = $event->getStmt();
        $groups = $function->getAttrGroups();

        foreach ($function->getParams() as $param) {
            $groups = [...$groups, ...$param->attrGroups];
        }

        Hooks::attributes($groups, $event->getStatementsSource());

        return null;
    }
}
