<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use EugeneErg\RegularExpression\RegularExpressionException;

use function array_map;
use function count;
use function implode;
use function sprintf;

/**
 * The pattern is right, but has no equivalent in the other syntax: every construct that stands in the way.
 */
final class UntranslatableException extends RegularExpressionException
{
    /**
     * @param list<Issue> $issues sorted by offset; none inside a construct refused whole
     * @param string $target the syntax it has no equivalent in: ECMA-262 or PCRE
     */
    public function __construct(string $pattern, public readonly array $issues, string $target = 'ECMA-262')
    {
        parent::__construct(
            sprintf(
                '%s has no %s equivalent: %s',
                $pattern,
                $target,
                implode('; ', array_map(static fn (Issue $issue): string => sprintf('%s at %d: %s', $issue->construct, $issue->offset, $issue->reason), $issues)),
            ) . (count($issues) === 0 ? '' : '.'),
            0,
        );
    }
}
