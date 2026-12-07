<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm\Issue;

use Psalm\Issue\PluginIssue;

/**
 * A pattern PCRE gives up on: an input makes it backtrack without end.
 */
final class RegularExpressionReDoS extends PluginIssue
{
}
