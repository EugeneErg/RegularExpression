<?php

declare(strict_types=1);
use Composer\Pcre\Preg;

const WORD = '/^[A-z]+$/D';

function preg(string $text, string $any): void
{
    preg_match('/^[A-z]+$/D', $text);
    preg_match(WORD, $text);
    preg_split(pattern: '/a$b/', subject: $text);
    preg_match('/^(a+)+$/', $text);
    preg_replace(['/x/', '/(y)/'], ['$0', '$1$2'], $text);
    preg_replace('/(\\w+) (\\w+)/', '$2 $1 \\0', $text);
    preg_replace('/(\\w+)/', '$10', $text);
    preg_replace('/(?<year>\\d+)/', '${year}', $text);
    preg_replace('/a/', 'US\\$1, \\\\1', $text);
    preg_replace_callback_array(['/[jpg|png]/' => strtoupper(...)], $text);
    preg_match('/(/', $text);
    preg_match($any, $text);
    $match = preg_match(...);
    preg_match('/^(?=.*\\d)[a-z]+$/D', $text);
    Preg::isMatch('/(/', $text);
    matches($text, '/[A-z]/');
    new RegexIterator(new ArrayIterator([]), '/(/');
    preg_match('/' . preg_quote($any) . '/', $text);
}
