<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;

/**
 * A pattern to go into a template: its tree, its modifiers, and how it is shown in messages.
 *
 * @internal
 */
final readonly class Part
{
    public function __construct(public Pattern $tree, public string $modifiers, public string $shown)
    {
    }
}
