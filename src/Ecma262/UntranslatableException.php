<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

use EugeneErg\RegularExpression\RegularExpressionException;

use function array_map;
use function count;
use function implode;
use function sprintf;

/**
 * The pattern is right, but has no ECMA-262 equivalent: every construct that stands in the way.
 */
final class UntranslatableException extends RegularExpressionException
{
    /**
     * @param list<Issue> $issues sorted by offset; none inside a construct refused whole
     */
    public function __construct(string $pattern, public readonly array $issues)
    {
        parent::__construct(
            sprintf(
                '%s has no ECMA-262 equivalent: %s',
                $pattern,
                implode('; ', array_map(static fn (Issue $issue): string => sprintf('%s at %d: %s', $issue->construct, $issue->offset, $issue->reason), $issues)),
            ) . (count($issues) === 0 ? '' : '.'),
            0,
        );
    }
}
