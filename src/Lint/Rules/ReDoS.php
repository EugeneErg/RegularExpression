<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\ReDoS\Detector;

use function sprintf;

/**
 * Repeats PCRE gives up on: each with the input that proves it, found by the ReDoS search within
 * the seconds the linter is given.
 */
final class ReDoS implements PatternRule
{
    public function codes(): array
    {
        return ['redos'];
    }

    public function checkPattern(Check $check): void
    {
        if ($check->scope->reDoSSeconds <= 0) {
            return;
        }

        foreach ((new Detector())->find($check->scope->regex, $check->scope->reDoSSeconds) as $vulnerability) {
            $check->report(
                'redos',
                // one that takes thousands of characters is a note
                $vulnerability->isLikely() ? Finding::WARNING : Finding::INFO,
                sprintf(
                    'can backtrack without end (%s ReDoS): %s; PCRE gives up on "%s"%s',
                    $vulnerability->kind,
                    $vulnerability->reason,
                    $vulnerability->attack,
                    $vulnerability->jit ? '' : ' without its JIT',
                ),
                $vulnerability->part,
                $vulnerability->fix,
                $vulnerability->length > 0 ? [$vulnerability->offset, $vulnerability->length] : null,
            );
        }
    }
}
