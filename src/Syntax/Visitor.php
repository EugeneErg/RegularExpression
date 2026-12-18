<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

/**
 * What Walker calls on each node of a tree: enter before the nodes inside it, leave after them.
 */
interface Visitor
{
    public function enter(SyntaxNode $node, Context $context): void;

    public function leave(SyntaxNode $node, Context $context): void;
}
