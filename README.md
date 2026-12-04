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

## Generating strings

```php
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpressionInformation;

RegularExpressionInformation::fromPattern('/[A-Z]\d{2,4}-(?<w>[a-z]+)=\k<w>/')->generate();   // "K738-qix=qix"

$generator = new StringGenerator(
    maxRepetition: 3,                                        // a+ gives 1 to 4 letters
    randomizer: new Random\Randomizer(new Random\Engine\Mt19937(42)),   // the same strings every run
);
RegularExpressionInformation::fromPattern('/\p{Cyrillic}+/u')->generate($generator);
```

A string the whole pattern matches: the tree is walked with random choices (a branch, a repeat count, a
character of a class), backreferences repeat what their group made, subroutine calls and recursion make the
group again, conditionals follow their condition. Characters come from printable ASCII first, then from the
rest of Latin-1 or Unicode when a class (`\p{Linear_B}`, `[^\x00-\x7f]`) allows none of those.

Lookarounds, `\b`, `^` and `$` are checked where they stand, and a sequence that breaks one is made again;
a positive lookbehind may also write its text over the end of what came before it, so `(?>.*)(?<=abcd)` or
`([ab])...(?<=\1)z` is met at once. A branch with an end anchor that more text must follow (`(\s|$)` before
`\w+`) is not taken. `(*ACCEPT)` ends the subroutine call or the match it is in. Every string is matched
against the whole pattern before it is returned. A pattern no string matches as a whole (`a^b`, `(?<=a)b`,
endless recursion) throws `RegularExpressionException` after `attempts` tries, and one longer than
`maxLength` at once. On the PCRE2 test suite, a string is found for every one of the 1 378 patterns that some
subject of the suite matches as a whole.

### Length, several strings, strings that do not match

```php
$info = RegularExpressionInformation::fromPattern('/[a-z]+@[a-z]+\.com/');

$info->generate(minLength: 12, maxLength: 12);              // "luhcy@pz.com"
$info->generateMany(5);                                     // five different addresses
$info->generateNonMatching();                               // "n\"bd@tjtr.ofm": an address, a little broken
$info->generateMany(5, minLength: 10, matching: false);     // five different non-addresses of 10 or more characters
```

Lengths are in characters: code points in UTF mode, bytes otherwise. With a length the walk aims at it: a length
is picked between the bounds, and branches and repeat counts are picked so the parts add up to it. Subroutine
calls and backreferences count with the lengths of their groups, so `/(..)\1/` is known to make only 4
characters and asking it for 3 throws at once. On the PCRE2 test suite, every length a pattern was seen to make
was hit.

A non-matching string is most often a matching one with a character taken out, put in, changed or moved —
a near miss, the kind that finds bugs in validation — and sometimes a random one, made from characters of the
pattern and printable ASCII. A pattern that matches every string (`/.*/s`) throws after `attempts` tries.

`generateMany()` returns different strings; when `attempts` strings in a row repeat ones already found
(`/a|b/` has only two), it throws and says how many it found.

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
