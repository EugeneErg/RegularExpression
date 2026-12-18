<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Optimize;

use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

/**
 * A rewrite of nodes, from the leaves up: each node is given with the nodes inside it rewritten
 * already, and after the passes before this one. It returns the node to put there: the same one,
 * another, or null to leave an item of a sequence out; an alternation stays an alternation, a
 * sequence a sequence.
 */
interface NodePass extends Pass
{
    public function rewrite(SyntaxNode $node, Step $step): SyntaxNode|null;
}
