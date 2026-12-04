<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data;

use EugeneErg\RegularExpression\RegularExpression;

function rules(string $subject, string $any): void
{
    RegularExpression::fromPattern('/(a/');
    new RegularExpression('a', 'q');
    new RegularExpression('a{2,1}');
    RegularExpression::fromPattern('/fine/')->withModifiers('Z');
    new RegularExpression($any);

    $match = RegularExpression::fromPattern('/(?<year>\\d{4})-(\\d\\d)/')->match($subject);
    $match?->group('yaer');
    $match?->group(3);
    $match?->group('year');
    $match?->capture('month');
    $match?->group($any);

    RegularExpression::fromPattern('/^(\\w+\\s?)*$/');
    RegularExpression::fromPattern('/^[a-z]+@[a-z]+\\.com$/');
}
