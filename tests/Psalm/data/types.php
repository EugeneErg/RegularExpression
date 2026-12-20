<?php

declare(strict_types=1);

namespace Tests\Psalm\Data;

use EugeneErg\RegularExpression\MatchResult;
use EugeneErg\RegularExpression\RegularExpression;

function types(string $email): void
{
    $regex = RegularExpression::fromPattern('/(?<user>\\w+)@(?<host>[\\w.]+)(?<tld>\\.com)?/');

    /** @psalm-trace $regex */
    $m = $regex->match($email);

    /** @psalm-trace $m */
    if ($m !== null) {
        $user = $m->group('user');

        /** @psalm-trace $user */
        $tld = $m->group('tld');

        /** @psalm-trace $tld */
        $has = $m->has('host');

        /** @psalm-trace $has */
        $m->group('hots');
    }

    $new = new RegularExpression('(a)(b)?');

    /** @psalm-trace $new */
    $all = $new->matchAll('ab');

    /** @psalm-trace $all */
    foreach ($all as $match) {
        $b = $match->group(2);

        /** @psalm-trace $b */
    }

    $i = RegularExpression::fromPattern('/(x)/')->withModifiers('i');

    /** @psalm-trace $i */
    $replaced = $regex->replace($email, static function ($match): string {
        /** @psalm-trace $match */
        $domain = $match->group('tld');

        /** @psalm-trace $domain */
        $match->group('hots');

        return $match->group('user');
    });

    /** @psalm-trace $replaced */
    $regex->replace($email, static function (MatchResult $typed): string {
        /** @psalm-trace $typed */
        return $typed->group(0);
    });
    $unknown = static fn (RegularExpression $r): string => $r->replace('x', static fn ($m): string => (string) $m->group(1));
    $plain = static function (RegularExpression $r): string|null {
        return $r->match('x')?->group(1);
    };

    $stamp = RegularExpression::template('{{a}}-{{b}}', ['a' => $new, 'b' => RegularExpression::fromPattern('/(?<n>\\d)/')->prefixed('p_')]);

    /** @psalm-trace $stamp */
    $digit = $stamp->match('x')?->group('p_n');
}
