<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data;

use EugeneErg\RegularExpression\RegularExpression;

use function PHPStan\Testing\assertType;

function types(string $subject, string $any): void
{
    $date = RegularExpression::fromPattern('/(?<year>\\d{4})-(\\d\\d)(?<day>-\\d\\d)?/');
    assertType('EugeneErg\\RegularExpression\\RegularExpression</(?<year>\\d{4})-(\\d\\d)(?<day>-\\d\\d)?/>', $date);

    $match = $date->match($subject);
    assertType('EugeneErg\\RegularExpression\\MatchResult</(?<year>\\d{4})-(\\d\\d)(?<day>-\\d\\d)?/>|null', $match);

    if ($match !== null) {
        assertType('string', $match->group(0));
        assertType('string', $match->group('year'));
        assertType('string', $match->group(2));
        assertType('string|null', $match->group('day'));
        assertType('string|null', $match->group(3));
        assertType('null', $match->group('nope'));
        assertType('EugeneErg\\RegularExpression\\Capture', $match->capture('year'));
        assertType('EugeneErg\\RegularExpression\\Capture|null', $match->capture('day'));
        assertType('true', $match->has('year'));
        assertType('bool', $match->has('day'));
        assertType('false', $match->has(9));
        assertType('string|null', $match->group($any));
    }

    foreach ($date->matchAll($subject) as $each) {
        assertType('string', $each->group('year'));
    }

    assertType('list<EugeneErg\\RegularExpression\\MatchResult</(?<year>\\d{4})-(\\d\\d)(?<day>-\\d\\d)?/>>', $date->matchAll($subject));

    // an untyped parameter gets the type; a typed one keeps its own
    $date->replace($subject, static function ($m): string {
        assertType('EugeneErg\\RegularExpression\\MatchResult</(?<year>\\d{4})-(\\d\\d)(?<day>-\\d\\d)?/>', $m);

        return $m->group('year');
    });

    $built = new RegularExpression('(a)|(b)', 'i');
    assertType('EugeneErg\\RegularExpression\\RegularExpression</(a)|(b)/i>', $built);
    assertType('EugeneErg\\RegularExpression\\RegularExpression</(a)|(b)/u>', $built->withModifiers('u'));
    assertType('string|null', $built->match($subject)?->group(1));

    assertType('EugeneErg\\RegularExpression\\RegularExpression', new RegularExpression($any));
}
