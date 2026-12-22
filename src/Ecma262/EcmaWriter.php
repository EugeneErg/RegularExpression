<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Ecma262;

/**
 * A pattern for ECMA-262.
 *
 * @internal
 */
final class EcmaWriter extends Writer
{
    protected function language(): string
    {
        return 'ECMA-262';
    }
}
