# String generators compared

This library and four other PHP generators of strings from patterns, on two sets of patterns, every
string checked with PCRE.

```bash
./run.sh          # the PCRE2 test suite
./run-corpus.sh   # patterns of popular libraries
php speed.php ours; php speed.php phpregex
```

The other generators: php-regex/regex-generator 2.0.0-RC1, ilario-pierbattista/reverse-regex 0.8.0 (a fork
of ReverseRegex), niklongstone/regex-reverse 0.4.0 (RegRev) and Faker's `regexify()` (fakerphp/faker 1.24).
Each runs with its defaults and a fixed seed where it takes one, a process per pattern with a 10 s limit.
"whole": the pattern matches the entire string; "partial": the pattern finds a match in it, as
`preg_match()` searches, but does not match all of it.

## Patterns of popular libraries

`corpus/corpus.jsonl`: the 671 different patterns written as one string literal as the first argument of a
`preg_*` call in the code (not the tests) of laravel/framework, symfony/validator and the Symfony components
they bring, respect/validation, egulias/email-validator, league/uri and nesbot/carbon with their
dependencies (`corpus/composer.json`, `corpus/extract.php`). Nobody picked them for this benchmark. Most
are made for searching, not for checking a whole value: 12 match no string as a whole, as
`(And|Or)(?=[A-Z])`, whose lookahead wants a letter after the match. For those this library makes a
string with a match in it (`generateContaining()`).

| | whole | partial | no match | error |
|---|---:|---:|---:|---:|
| eugene-erg/regular-expression | 659 | 12 | 0 | 0 |
| php-regex/regex-generator | 647 | 17 | 0 | 7 |
| ReverseRegex | 298 | 36 | 102 | 235 |
| RegRev | 336 | 34 | 97 | 204 |
| Faker `regexify()` | 170 | 137 | 364 | 0 |

## The PCRE2 test suite

The 1 378 patterns of the PCRE2 test suite that some subject of the suite matches as a whole. This
library's generator was fixed on this set (every pattern it missed was a bug), so it is not an independent
test for it; the corpus above is.

| | whole | partial | no match | error |
|---|---:|---:|---:|---:|
| eugene-erg/regular-expression | 1 378 | 0 | 0 | 0 |
| php-regex/regex-generator | 1 348 | 10 | 0 | 20 |
| ReverseRegex | 220 | 71 | 180 | 907 |
| RegRev | 234 | 68 | 647 | 429 |

## Speed

`speed.php`: over the corpus, a pattern read once and 20 strings made from it in one process — the time
of one string once the pattern is known, as in `generateMany()` or a data provider.

| | median | 90th percentile |
|---|---:|---:|
| eugene-erg/regular-expression | 8 µs | 25 µs |
| php-regex/regex-generator | 89 µs | 138 µs |

The first string of a pattern costs more: reading it, and here the time PHP takes to load the classes
(the median in a fresh process is 36 ms for this library, 116 ms for PHPRegex). ReverseRegex, RegRev and
`regexify()` are faster still (1–11 ms in a fresh process) on what they support.

## PHPRegex in development

2.0.0-RC1 of 14 November 2026 is the newest release. Its repository on 22 December 2026 (43acded) does better: 655 whole,
16 partial and no errors on the first set, 1 359 whole, 9 partial and 10 errors on the second, and 11 µs a string at the median,
26 µs at the 90th percentile.

PHP 8.3.6, PCRE2 10.42.
