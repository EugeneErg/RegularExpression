<?php

declare(strict_types=1);

namespace Tests\Cli\data\scan;

use EugeneErg\RegularExpression\RegularExpression;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * What regex scan is read on in the tests: each pattern a kind of place patterns are kept in.
 */
final class Patterns
{
    private const RANGE = '/^[A-z]+$/';

    private const BACKWARDS = '[z-a]';

    #[Assert\Regex(pattern: '/^(a+)+$/')]
    public string $name = '';

    public function run(string $subject): void
    {
        preg_match(self::RANGE, $subject);
        preg_match('/(/', $subject);
        preg_replace(['/ok/', '/' . self::BACKWARDS . '/'], '', $subject);
        new RegularExpression('^(\\d+)*$');
        RegularExpression::fromPattern('/a/')->withModifiers('ix');
        Route::get('/u/{id}', static fn () => 1)->name('u')->where('id', '[A-z]+');
        preg_match('/^ok$/D', $subject);
        preg_match($subject, $subject);
    }
}
