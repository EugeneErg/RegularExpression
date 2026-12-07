<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm\Issue;

use Psalm\Issue\PluginIssue;

/**
 * A group asked of a match by a number or name the pattern does not have.
 */
final class UnknownRegularExpressionGroup extends PluginIssue
{
}
