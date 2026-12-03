# regular-expression

PCRE patterns as objects: match, replace, grep and split without `preg_*` boilerplate, and the syntax tree
of a pattern — its groups, the lengths it can match, the pattern written back in a canonical form.

```bash
composer require eugene-erg/regular-expression
```

## Matching and replacing

```php
use EugeneErg\RegularExpression\RegularExpression;

$date = RegularExpression::fromPattern('/(?<year>\d{4})-(?<month>\d\d)/');

$date->match('on 2026-12-03');
// [0 => '2026-12', 'year' => '2026', 1 => '2026', 'month' => '12', 2 => '12']

$date->replace('2026-12', '$2/$1')->value;      // '12/2026'
$date->split('a2026-12b');                      // ['a', 'b']
```

- `match()`, `matchAll()`, `matchOffsetCapture()`, `matchOffsetCaptureAll()` give only the groups that took part
  in the match (an unmatched optional group is left out, not `''`).
- `replace()`, `replaceCallback()`, `multiReplace()`, `multiReplaceCallback()` return the result with the count
  of replacements; `RegularExpressions` applies several patterns at once, with one callback or one per pattern
  (`Callables`).
- `grep()`, `split()`, `splitOffsetCapture()`.
- An invalid pattern throws `RegularExpressionException` when the object is created.
- `RegularExpression::fromString('a.b')` is a pattern that matches exactly that text.

The pattern, delimiters and modifiers are kept apart: `new RegularExpression('/', 'a/b', '/', RegularExpression::PCRE_CASELESS)`
is written as `/a\/b/i` — the delimiter is escaped where the pattern has it unescaped.

## The syntax tree

```php
use EugeneErg\RegularExpression\RegularExpressionInformation;

$info = RegularExpressionInformation::fromPattern('/(?<year>\d{4})-(\d\d)?/');

$info->getGroups();     // [1 => 'year', 2 => null]
$info->getMinLength();  // 5
$info->getMaxLength();  // 7, or null when unlimited
(string) $info;         // '(?<year>\d{4})-(\d\d)?'
$info->tree;            // Syntax\Nodes\Pattern
```

The tree is made of immutable nodes (`Syntax\Nodes`): `Alternation` of `Sequence`s of `Literal`, `CharacterType`
(`\d`, `.`, `\R` …), `UnicodeProperty`, `CharacterClass` (with `Range`, `PosixClass`), `Quantified`, `Group`
(capturing with number and name, non-capturing with options, atomic, branch reset, lookarounds, script runs),
`Conditional`, `Backreference`, `Subroutine`, `Assertion`, `OptionSetting`, `Verb`, `Callout`. Each writes itself
back with `__toString()` and knows its minimal and maximal length.

It covers the PCRE2 syntax PHP uses: escapes in every form (`\x{…}`, `\o{…}`, `\cX`, `\N{U+…}`, octal or
backreference by the PCRE rules), `\Q…\E`, classes with POSIX names, all quantifier forms, named groups in the
three syntaxes, branch reset, relative references, recursion and subroutine calls, conditionals, verbs,
callouts, start-of-pattern options, comments, and the `x`/`xx` modes — also switched on inside a pattern with
`(?x)`. Relative references are resolved to numbers, `n` (no auto capture) is honoured in numbering.

- The pattern written back is canonical: comments and extended-mode spaces are dropped, escapes are
  normalised (`\x41` → `A`, `a{0,}` → `a*`, `\k'n'` → `\k<n>`), and it means the same in every mode.
  `toRegularExpression()` gives it back with the original delimiters and modifiers.
- Lengths are in characters (bytes without `u`). Backreferences and recursion count as 0 to unlimited;
  `\K` and `(*ACCEPT)` are not taken into account.
- `{,3}` and spaces inside braces are quantifiers since PCRE2 10.43 and text before: the installed version
  decides, or pass one: `fromRegularExpression($re, '10.43')`.

### Checked against PCRE

`PcreConformanceTest` reads the 3 000+ patterns of the PCRE2 test suite (see `tests/Fixtures`) as normal and as
extended patterns, and checks every one the installed PCRE compiles against PCRE itself: the groups are
PCRE's; the pattern written back compiles, reads back to itself and matches each of the suite's 6 600
subjects exactly as the original; every match is within the computed lengths.

The grammar is a PEG grammar of [eugene-erg/peg-parser](https://github.com/EugeneErg/peg-parser).

## Development

```bash
composer check   # pint, phpstan (level max), phpunit
```
