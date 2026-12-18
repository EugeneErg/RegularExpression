<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize;

/**
 * A rewrite of the optimizer: a NodePass rewrites nodes of the tree, a ModifierPass the modifiers.
 * Each is kept only when PCRE matches the same with it; write one and give it to the optimizer:
 *
 *     $optimizer = Optimizer::default()->with(new MyPass());
 */
interface Pass
{
    /**
     * Its name, such as "classes": Optimizer::without() leaves it out by it.
     */
    public function name(): string;
}
