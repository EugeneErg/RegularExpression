<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm\Issue;

use Psalm\Issue\PluginIssue;

/**
 * A pattern of constant strings that PCRE does not compile.
 */
final class InvalidRegularExpression extends PluginIssue
{
}
