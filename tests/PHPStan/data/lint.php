<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data;

use EugeneErg\RegularExpression\RegularExpression;

function lint(): void
{
    RegularExpression::fromPattern('/^[A-z]+$/D');
    RegularExpression::fromPattern('/[0-9]+/');
    RegularExpression::fromPattern('/^\\d+$/D');
}
