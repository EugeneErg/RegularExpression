<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize\Passes;

use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Optimize\ModifierPass;
use EugeneErg\RegularExpression\Optimize\Step;

use function sprintf;
use function str_replace;

/**
 * Modifiers that change nothing in the pattern, as the linter finds them, are left out.
 */
final class Modifiers implements ModifierPass
{
    public function name(): string
    {
        return 'modifiers';
    }

    public function rewriteModifiers(string $modifiers, Step $step): string
    {
        foreach (Linter::default()->lint($step->scope->regex, 0) as $finding) {
            if ($finding->rule === 'modifier.unused') {
                $modifiers = str_replace($finding->part, '', $modifiers);
                $step->change(sprintf('the %s modifier, which changes nothing, is left out', $finding->part));
            }
        }

        return $modifiers;
    }
}
