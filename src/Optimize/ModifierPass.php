<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize;

/**
 * A rewrite of the modifiers of the pattern, after the nodes.
 */
interface ModifierPass extends Pass
{
    public function rewriteModifiers(string $modifiers, Step $step): string;
}
