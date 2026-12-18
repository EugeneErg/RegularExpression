<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

use Closure;
use EugeneErg\RegularExpression\Syntax\Context;

use function str_replace;

/**
 * What a rule is given: where the node is, what is known of the pattern, and where to report.
 */
final readonly class Check
{
    /**
     * @param Closure(Finding): void $sink
     */
    public function __construct(public Context $context, public Scope $scope, private Closure $sink)
    {
    }

    /**
     * @param Finding::ERROR|Finding::INFO|Finding::WARNING $severity
     * @param string $part the part of the pattern it is about, as the syntax tree writes it
     * @param string|null $fix what to write instead of the part
     */
    public function report(string $code, string $severity, string $message, string $part, string|null $fix = null): void
    {
        ($this->sink)(new Finding($code, $severity, $message, str_replace("\0", '\\0', $part), $fix));
    }
}
