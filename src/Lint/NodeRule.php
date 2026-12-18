<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

/**
 * A rule called on every node of the tree, before the nodes inside it, with the node's place in
 * $check->context.
 */
interface NodeRule extends Rule
{
    public function checkNode(SyntaxNode $node, Check $check): void;
}
