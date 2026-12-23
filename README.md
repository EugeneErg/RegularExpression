# regular-expression

Random strings from PCRE patterns, for tests: strings a pattern matches, of the length you ask for, and
strings it does not match — near misses that find the bugs in validation. It reads the whole PCRE2 syntax
PHP uses (lookarounds, backreferences, recursion, conditionals, verbs) and finds a string for every
pattern of the PCRE2 test suite that has one. Around it, patterns as objects: matching, replacing and
splitting with exceptions instead of `preg_*`'s silent `false` and `null`, and the syntax tree of a pattern.

**Documentation:** https://eugeneerg.github.io/docs/regex/ — guides, recipes and a comparison
with composer/pcre, spatie/regex, T-Regx, PHPRegex and ReverseRegex.

```bash
composer require eugene-erg/regular-expression
```

```php
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;

$username = RegularExpression::fromPattern('/[a-z][a-z0-9_]{2,15}/');
$strings = new StringGenerator();

$strings->generate($username);                            // e.g. "efehgezbxr5615ph"
$strings->generate($username, minLength: 3, maxLength: 3);  // e.g. "efe"
$strings->generateMany($username, 5, matching: false);      // e.g. ["_f2", "]1K", "hm07eJtajfl", …]: none is a username as a whole
$username->matches('bob_42');                             // true
```

The pattern is the object, the tools take it: `StringGenerator`, `Lint\Linter`, `Optimize\Optimizer`,
`ReDoS\Detector`, `Explain\Explainer`, `Pcre\Requirements`. Each is a class of its own, with what it can be
given — rules, passes, a random source — and none is a method of the pattern.

## Generating strings

```php
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;

(new StringGenerator())->generate(RegularExpression::fromPattern('/[A-Z]\d{2,4}-(?<w>[a-z]+)=\k<w>/'));   // "K738-qix=qix"

$generator = new StringGenerator(
    maxRepetition: 3,                                        // a+ gives 1 to 4 letters
    randomizer: new Random\Randomizer(new Random\Engine\Mt19937(42)),   // the same strings every run
);
$generator->generate(RegularExpression::fromPattern('/\p{Cyrillic}+/u'));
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
endless recursion) throws `Generation\NoStringFoundException` after `attempts` tries, and one longer than
`maxLength` at once. On the PCRE2 test suite, a string is found for every one of the 1 378 patterns that some
subject of the suite matches as a whole.

### Patterns for searching

A pattern made to search a text may match no string as a whole: `(And|Or)(?=[A-Z])` wants a letter after the
match. `generateContaining()` makes a string the pattern finds a match in, as `preg_match()` searches — the
lookaheads at its end and the lookbehinds at its start made into text around the match:

```php
(new StringGenerator())->generateContaining(RegularExpression::fromPattern('/(And|Or)(?=[A-Z])/'));   // e.g. "OrR"
```

### With Faker

```php
use EugeneErg\RegularExpression\Faker\RegularExpressionProvider;

$faker->addProvider(new RegularExpressionProvider($faker));

$faker->regex('/(?<w>[a-z]+)=\k<w>/');           // what regexify() cannot do
$faker->regex('/\w+/', minLength: 12, maxLength: 12);
$faker->regexNot('/[A-Z]{3}-\d{4}/');            // a near miss
$faker->unique()->regex('/[a-z]{3}/');
```

`$faker->seed()` makes the strings repeat. `fakerphp/faker` is not a dependency: install it yourself.

### The simplest string, for people to read

```php
(new StringGenerator())->simplest(RegularExpression::fromPattern('/^[A-Z]{3}-\d{4}$/'));   // "AAA-0000", every time
```

The first branch, the fewest repeats, the plainest character of each class — a small letter, a capital, a
digit, other printable ASCII — and the case as written. Where a lookaround or a backreference refuses that
string, the search goes on with a fixed seed and any character. No randomness: a pattern gives the same string
every time and in every 3.x release, held by a test over 671 real patterns. For examples in documentation
and in messages. A pattern that cannot match throws `Generation\NoStringFoundException`.

### Length, several strings, strings that do not match

```php
$email = RegularExpression::fromPattern('/[a-z]+@[a-z]+\.com/');
$strings = new StringGenerator();

$strings->generate($email, minLength: 12, maxLength: 12);              // "luhcy@pz.com"
$strings->generateMany($email, 5);                                     // five different addresses
$strings->generateNonMatching($email);                                 // "n\"bd@tjtr.ofm": an address, a little broken
$strings->generateMany($email, 5, minLength: 10, matching: false);     // five different non-addresses of 10 or more characters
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

## Matching and replacing

```php
use EugeneErg\RegularExpression\MatchResult;
use EugeneErg\RegularExpression\RegularExpression;

$date = RegularExpression::fromPattern('/(?<year>\d{4})-(?<month>\d\d)/');

$match = $date->match('on 2026-12-03');   // MatchResult, or null when nothing matches
$match->text();                           // '2026-12'
$match->offset();                         // 3
$match->group('year');                    // '2026'
$match->groups();                         // [0 => '2026-12', 'year' => '2026', 1 => '2026', 'month' => '12', 2 => '12']

$date->matches('2026-12');                                       // true
$date->matchAll('2026-12, 2027-01');                             // list<MatchResult>
$date->replace('2026-12', '$2/$1');                              // '12/2026'
$date->replace('2026-12', fn (MatchResult $m): string => $m->group('month'), count: $count);   // '12', $count = 1
$date->replace(['a' => '2026-12', 'b' => 'none'], '$1');         // ['a' => '2026', 'b' => 'none']
$date->filter(['2026-12', 'none']);                              // [0 => '2026-12']
(new RegularExpression(','))->split('a,b,,c', withoutEmpty: true);   // ['a', 'b', 'c']
```

- A match holds only the groups that took part in it: an optional group that did not is missing
  (`group()` gives null, `has()` false), not `''`. `capture()` gives a group's text with its offset in bytes.
- Every `preg_*` error — the backtrack limit, broken UTF-8 — throws `RegularExpressionException`; it is never
  taken for "no match".
- An invalid pattern or modifier throws `InvalidPatternException` (a `RegularExpressionException`) when the object
  is created.
- `RegularExpression::literal('a.b')` is a pattern that matches exactly that text; `quote()` gives the escaped text.
- `RegularExpression::template('^{{user}}@{{domain}}$', ['user' => $input, 'domain' => 'example.com'])` puts values
  from users into a pattern as plain text — escaped for every mode, the `x` modifier and character classes
  included; a list of values matches any one of them. A placeholder without a value, or a value without a
  placeholder, throws.
- `RegularExpressions` applies several patterns one after another, with one replacement for all or one each
  (strings and callbacks mixed).

### A pattern made of patterns

A `RegularExpression` given to `template()` goes in as a part of the pattern, not as text. Gluing patterns as
strings breaks them without a word — `\1` of the second points at a group of the first, an `i` spills over or is
lost, two `(?<h>…)` do not compile; here each part keeps its meaning:

```php
$date = RegularExpression::fromPattern('/(\d{4})-(\d\d)-(\d\d)/');
$time = RegularExpression::fromPattern('/(?<hour>\d\d):(\d\d)/i');

$stamp = RegularExpression::template('^(["\']?){{date}}T{{time}}\1$', ['date' => $date, 'time' => $time]);
// /^(["']?)(\d{4})-(\d\d)-(\d\d)T(?i:(?<hour>\d\d):(\d\d))\g{1}$/

$stamp->match('"2026-12-20T10:30"')?->group('hour');   // '10'

$span = RegularExpression::template('{{from}}-{{to}}', [
    'from' => $time->prefixed('from_'),   // (?<from_hour>…): one part twice needs its names apart
    'to' => $time->prefixed('to_'),
]);
```

- A part is grouped where it needs to be, so `{{part}}+` repeats it whole and `a|b` stays apart. Its options
  (`i`, `m`, `s`, `x`, `n`, `U`) hold inside it only, and the template's do not reach in.
- Group numbers move to where the groups now stand — in the parts, and in the template after them: the
  date's groups are 2–4 now, and a number in the template is a group of the template. Names stay; refer to a
  group of a part by its name.
- It throws, rather than build something else: a part in a character class or `(?|…)`, a part that calls the
  whole pattern with `(?R)` or has start options such as `(*UTF)`, a part that disagrees with the template on
  `u`, `D` or `A`, a group name given twice (unless the template has `J`).
- Anchors stay as written: a validator `/^\d{4}$/` keeps its `^` and `$` inside the template. The linter
  points out an anchor that can no longer match where it stands.
- A list may mix parts and text: `['x' => [$date, 'today']]` is one of them.
- `(*COMMIT)`, `(*PRUNE)`, `(*SKIP)` and `(*THEN)` hang on PCRE's start-of-match optimizations, which what
  stands before a part changes: `/a?(?=b(*COMMIT)c|)d/` finds `d` in `bd`, and with `(*NO_START_OPT)` nothing.
- PHPStan and Psalm know the groups of a template made of constants, parts given as variables included.

The pattern, modifiers and delimiter are kept apart: `new RegularExpression('a/b', 'i')` is written as
`/a\/b/i` — the delimiter is escaped where the pattern has it unescaped. `fromPattern()` reads one written with
any delimiter, `{…}` and the other mirrored pairs too.

## The syntax tree

```php
$re = RegularExpression::fromPattern('/(?<year>\d{4})-(\d\d)?/');

$re->groups();        // [1 => 'year', 2 => null]
$re->minLength();     // 5
$re->maxLength();     // 7, or null when unlimited
$re->syntaxTree();    // Syntax\Nodes\Pattern, read once
$re->normalize();     // the pattern written back from the tree: /(?<year>\d{4})-(\d\d)?/
```

To read or rewrite the tree, `Syntax\Walker` visits its nodes and `Syntax\Transformer` rebuilds it, each node
with its `Syntax\Context`: the nodes around it and its neighbours, the options in effect (`(?i)` and `(?i:…)`
counted, as PCRE2 does), whether it is inside a lookaround or a repeat, and whether it ends the match.

```php
use EugeneErg\RegularExpression\Syntax\{Context, Transformer, Walker};

Walker::walk($re->syntaxTree(), function (SyntaxNode $node, Context $context): void {
    if ($node instanceof Literal && $context->has('i')) { /* … */ }
}, $re->modifiers);
Walker::children($node); // the nodes right inside one, whatever its kind

// leaves first: the callable gets each node with the nodes inside it rebuilt; null leaves an item out
$tree = Transformer::transform($re->syntaxTree(), fn (SyntaxNode $node, Context $context): ?SyntaxNode =>
    $node instanceof CharacterClass && (string) $node === '[0-9]' ? new CharacterType('d') : $node);
```

The linter and the optimizer are built on them.

The tree knows where the parser found each node: an offset and a length in characters of the pattern without its
delimiters (code points when the pattern is UTF-8), the same in bytes, and the text written there. A node built
later, by a `Transformer` callable or by hand, has no position; the nodes the callable keeps keep theirs.

```php
$tree = RegularExpression::fromPattern('/^пр(?>a|b)c++$/u')->syntaxTree();
$position = $tree->positions->of($node);   // Syntax\Position or null
$position->offset;                          // 10 for c++: characters, then byteOffset 12 in bytes
$position->text;                            // 'c++'
```

A recursive pattern, with `(?(DEFINE)…)`, `(?&name)` or `(?R)`, can be made a parser that gives the tree of a
subject, which PCRE cannot: [eugene-erg/regex-grammar](https://github.com/EugeneErg/regex-grammar).

## ReDoS

`ReDoS\Detector` finds the repeats that make PCRE backtrack without end, and proves each one with an input:

```php
use EugeneErg\RegularExpression\ReDoS\Detector;

$v = (new Detector())->find(RegularExpression::fromPattern('/^(\w+\s?)*$/'))[0];

$v->kind;     // "exponential", or "polynomial": as a power of the length
$v->shortest; // 20: the bytes of the shortest input that is too much; $v->isLikely(): not more than 1,000
$v->jit;      // true: also with PCRE's JIT, which PHP has on where it can
$v->part;     // "(\w+\s?)*"
$v->offset;   // 1, and $v->length 9: where it is, in characters of the pattern without its delimiters
$v->reason;   // "it repeats a part that repeats itself: a run of text can be split between the two in very many ways"
$v->attack;   // "sssss…s!": preg_match() on it exhausts the backtrack limit
$v->fix;      // "(\w+\s?)*+": the repeat made possessive — check the pattern still matches what it should
```

Every repeat that can run long is a suspect. For each, inputs are built the way ReDoS inputs are — text leading to the
repeat, a piece that it and a repeat after it can share, many times, an ending that breaks the match — and PCRE itself runs
them, without its JIT and with the default backtrack limit; then longer ones with the JIT. A repeat is reported only when
PCRE gives up, so its own optimisations (a required character missing, auto-possessification) never raise a false alarm.
An empty list is not a proof of safety; the search stops after `find($regex, seconds: 5.0)`.

The linter, `regex scan` and the analysers warn when a text of 1,000 bytes or less is enough. `^(.+)\[(.+)\]$` takes 1,500 and
more, and is a note: PHP gives up on such a text in milliseconds, and `preg_match()` returns `false`.

On 10,403 patterns of 27 open-source projects, Symfony, Laravel, WordPress, Drupal and Moodle among them, it finds 612 that
PCRE gives up on, 135 of them with 1,000 bytes or less.

## Linting and optimizing

`Lint\Linter` finds the parts of a pattern that are most likely mistakes, and those that can be written plainer:

```php
use EugeneErg\RegularExpression\Lint\Linter;

foreach (Linter::default()->lint(RegularExpression::fromPattern('/^(?:jpe?g|png|gif)$|[A-z]+\.[jpg|png]/')) as $finding) {
    echo "$finding->severity $finding->rule: $finding->message ($finding->part → $finding->fix)\n";
}
// warning class.suspiciousRange: the range A-z takes the punctuation between letters and digits too (A-z → A-Za-z)
// warning class.alternation: | in a class is a character like any other: … ([jpg|png] → (?:jpg|png))
```

- **Errors**: a character of several bytes in a class or repeated, without `u` — `[é]`, `é+`.
- **Likely mistakes**: anchors that bind one branch (`^a|b|c$`), ranges across punctuation (`[A-z]`), words in a
  class (`[jpg|png]`), `\1` in a class (a character, not a reference), `\p{L}` without `u`; parts that never
  match — `a^b`, `a$b`, `a\bb`, `\1` before group 1, `a*+a`, `(?=a)b`, `(?:dog|dogs)` at the end; a lazy repeat
  ending the pattern, a repeat of what can match nothing, a repeated assertion, `(.|\n)`, a branch written
  twice, `{0}`, ReDoS; an emoji or an accented letter of several characters in a class (`[👨‍👩‍👧]`), `a{,3}` and
  `a{ 1, 3 }`, which are text before PCRE2 10.43 and repeats since; the dot of a host or an extension
  (`/www.example.com/`, `/.php$/`), numbers in a class (`[1-12]` is 1 or 2), `\d{1-3}`, `[\s\b]`, where `\b` is the
  backspace, `\x{e9}` without `u`, a byte and not é.
- **Likely mistakes, by [proof](#comparing-patterns)**, however far apart their reasons are: a pattern no string
  matches (`^(?=.*\d)[a-z]+$`), a branch that changes nothing (`(?:[\w%]|%[0-9A-F]{2})*`, where the class takes the `%` already),
  a group that is always empty (`^\w+(\d*)$`).
- **Notes** (`info`): `[0-9]` → `\d`, `\d\d\d\d` → `\d{4}`, `(?:a|b)` → `[ab]`, `(?:ab)c` → `abc`, `(?:ab|)` →
  `(?:ab)?`, members a class has twice, `[a-a]`, `{1}`, a class of one member, modifiers that change nothing or
  are on already, a repeated group that keeps only its last repetition, a group that only captures nothing,
  invisible characters written as they are, a lookaround that changes nothing (`(?!a)b`), the end of a
  lookahead that repeats (`(?=.*\d.*)`), `".*?"` → `"[^"\n]*"` and a lazy repeat that need not be, where proven, spaces in a
  row, and `^…$` letting a final line break through (`\z` does not).

50 rules in all. A rule says something only when it is sure. Tested on the PCRE2 test suite and on 671 patterns from real code:
each part said never to match changes nothing when made `(*FAIL)`, and each simplification matches the same.

The rules are classes of `Lint\Rules`, each reporting the codes its `codes()` lists. Leave codes out, or add a
rule of your own — a `NodeRule` judges each node of the tree with its `Syntax\Context`, a `PatternRule` the
pattern as a whole:

```php
use EugeneErg\RegularExpression\Lint\{Check, Finding, Linter, NodeRule};

$linter = Linter::default()->without('class.single', 'redos');

$linter = $linter->with(new class implements NodeRule {
    public function codes(): array { return ['team.noDotStar']; }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if ((string) $node === '.*' && !$check->context->atEnd()) {
            $check->report('team.noDotStar', Finding::WARNING, '.* in the middle backtracks', (string) $node);
        }
    }
});

$linter->lint($regex);
```

A finding tells its place in the pattern too: `$finding->offset` and `$finding->length`, in characters, without the
delimiters — null where a finding is of the pattern as a whole.

`vendor/bin/regex lint` and `scan` take `--without=class.single,redos`; the PHPStan extension and the Psalm plugin
`lintWithout`.

`Optimize\Optimizer` makes the simplifications:

```php
use EugeneErg\RegularExpression\Optimize\Optimizer;

$o = Optimizer::default()->optimize(RegularExpression::fromPattern('/(?:[0-9][0-9][0-9][0-9])-(?:a|b)/i'));
$o->optimized;   // /\d{4}-[ab]/i
$o->changes;     // ['[0-9] becomes \d', '\d\d\d\d becomes \d{4}', …]
```

Every rewrite keeps what the pattern matches, groups and offsets included: it is [proven](#comparing-patterns) for
every subject, and `$o->proven` says so. Where a pattern is beyond proof (a backreference, recursion), PCRE checks
the rewrite on strings made from both patterns and their near misses. A rewrite that fails either is dropped.

The rewrites are passes of `Optimize\Passes`: `branches`, `characters`, `groups`, `quantifiers`, `lazy end`,
`classes`, `digits`, `modifiers`. Leave some out, or add your own — a `NodePass` rewrites nodes from the leaves
up with their `Syntax\Context`, a `ModifierPass` the modifiers; a pass that changes what the pattern matches is
dropped by the same check:

```php
use EugeneErg\RegularExpression\Optimize\{NodePass, Optimizer, Step};

Optimizer::default()->without('digits', 'lazy end')->optimize($regex);

Optimizer::default()->with(new class implements NodePass {
    public function name(): string { return 'team.digitClass'; }

    public function rewrite(SyntaxNode $node, Step $step): ?SyntaxNode
    {
        // \d → [0-9]: the same without u
        if ($node instanceof CharacterType && $node->type === 'd' && !$step->scope->utf) {
            $step->change('\d becomes [0-9]');

            return new CharacterClass(false, new Range(new Literal(0x30), new Literal(0x39)));
        }

        return $node;
    }
})->without('digits')->optimize($regex);
``` The PHPStan extension reports the errors and likely mistakes of constant patterns; the
notes with `parameters: regularExpression: {lintSimplifications: true}`, none with `lint: false`, all but some
with `lintWithout: [class.single, …]`.

## Comparing patterns

`Automata\Comparer` answers for every subject there is, not for a sample, and gives the shortest one that refutes:

```php
use EugeneErg\RegularExpression\Automata\Comparer;

$comparer = new Comparer();
[$old, $new] = [RegularExpression::fromPattern('/^(?:[a-z]|[0-9])+$/'), RegularExpression::fromPattern('/^[a-z\d]+$/')];

$comparer->same($old, $new)->holds;             // true: proven, a rewrite that changes nothing
$comparer->same($old, $new, groups: false);     // the whole match only
$comparer->matchSame($old, $new);               // a match in the same subjects, wherever it is
$comparer->includes($wide, $narrow);            // $wide finds a match in every subject $narrow does
$comparer->disjoint($a, $b);                    // no subject has a match of both: two routes that never clash

$no = $comparer->same(RegularExpression::fromPattern('/^\d+$/'), RegularExpression::fromPattern('/^\d+$/D'));
$no->holds;     // false
$no->subject;   // "0\n"
```

`same()` is about `$matches`: with `true`, `preg_match()` from any offset, `preg_match_all()`, `preg_replace()` and
`preg_split()` give the same with either pattern, groups included. Both are followed over all subjects at once, in
the order PCRE tries things, so `a|ab` and `ab|a` differ; lookarounds, atomic groups, possessive and lazy repeats, `\b`,
anchors and `$` before a last line break count.

- `holds` is `true`, `false` or `null`, unknown, with the `reason`: backreferences, recursion, conditions on groups,
  `\X`, `\K`, verbs such as `(*SKIP)`, groups captured in a lookaround, one pattern with `u` and one without, or
  more `steps` than given (200 000).
- A `false` is confirmed by PCRE on the subject before it is given.
- The proof is of what the patterns mean for the characters of the PCRE in use; it does not say PCRE stays within `pcre.backtrack_limit`.

The engine behind it is checked against PCRE itself: on the PCRE2 test suite and 671 patterns from real code, what it
matches, with all groups, is what `preg_match()` does.

## PCRE versions

PHP uses the PCRE2 it was built with: 10.42 in PHP 8.3, newer in PHP 8.4, the system's one in many
distributions (`PCRE_VERSION` says which). `Pcre\Requirements::of()` lists the syntax a pattern uses that not
every release has, with the release that brought it; `minimum()` gives the oldest that reads the pattern:

```php
use EugeneErg\RegularExpression\Pcre\Requirements;

(new Requirements())->of(RegularExpression::fromPattern('/(*pla:\d)(?1(2))/'));
// ['calls that return groups: (?1(2,3))' => '10.47', 'alphabetic assertion names: (*pla:…), (*atomic:…)' => '10.33']

(new Requirements())->minimum(RegularExpression::fromPattern('/a{,3}/'));   // "10.43": text before, a quantifier since
```

The versions come from PCRE2's ChangeLog, from 10.23 on. They are checked against PCRE2 10.42 itself on the
PCRE2 test suite: every pattern 10.42 compiles needs nothing newer, and every one it rejects that a newer PCRE
compiles needs something newer. `syntaxTree('10.42')` reads a pattern as a given version does.

A project that runs on several versions of PHP says so, and is told what of its patterns some of them refuse:

```bash
vendor/bin/regex scan src --php='>=8.1'   # --php alone: the versions composer.json here requires
```

```
src/Name.php:12: /^\p{Kawi}$/u: PHP 8.1 to 8.3 refuses it with its own PCRE: scripts of a newer Unicode: \p{Kawi} came with PCRE2 10.43 … [php.refused]
```

`php: '>=8.1'` does it in PHPStan's `regularExpression` parameters, `<php>` in the Psalm plugin, `php` in the options of the
language server, `Linter::default()->forPhp(PhpRange::of('>=8.1'))` in code. Each version is judged by the PCRE2 it brings
(`PhpRange::PCRE`: 10.39 in PHP 8.1, 10.44 in 8.4 and 8.5); a PHP built with the system's library has that one. The PHP
that runs the check must take the pattern itself: run it on the newest.

## ECMAScript: JavaScript and JSON Schema

A PCRE pattern written in ECMA-262, matching the same strings — for a JSON Schema `pattern`, an OpenAPI
document, a form checked in the browser:

```php
use EugeneErg\RegularExpression\Ecma262\{Translator, UntranslatableException};

$translation = (new Translator())->fromPcre(RegularExpression::fromPattern('/^[\w.-]+@\w+\.com$/iu'));
$translation->pattern;           // ^[\p{L}\p{N}\-._]+@[\p{L}\p{N}_]+\.[Cc][Oo][Mm](?=\n?$)  for new RegExp(…, 'u')
$translation->unicodeOnly;       // true: right only with the u flag
$translation->needsLookbehind;   // false: no (?<=…), which Safari before 16.4 lacks
```

What PCRE and ECMA-262 read differently is written out, so the translation needs no flag but `u`:

- What a class, `\d`, `\w`, `\s`, `.` or a letter under `i` takes is asked of PCRE itself, character by
  character: PHP's `u` makes `\d` and `\w` Unicode (`\p{Nd}`, `[\p{L}\p{N}_]`, where ECMA-262 has ASCII), `\s` is
  the space PCRE counts, `i` gives the cases PCRE matches (`k` → `[Kk]` and the Kelvin sign U+212A).
- `$` without `D` lets a final line break through: `(?=\n?$)`; `m` makes `^` and `$` PCRE's, which end lines at
  `\n` only. `\b` with `u` is PCRE's Unicode word boundary.
- Possessive repeats and atomic groups become a lookahead and a backreference, `(?=(a+))\1`, the groups after
  them renumbered; `\R` stays atomic; `U` swaps greedy and lazy; `A` anchors; `(*FAIL)` is `(?!)`.

What has no equivalent is refused, all of it at once, in the order of the pattern, with offsets in characters:

```php
try {
    (new Translator())->fromPcre(RegularExpression::fromPattern('/(a)?b\1|(?R)/'));
} catch (UntranslatableException $exception) {
    foreach ($exception->issues as $issue) {
        // 5, 2, '\1', IssueKind::UnsetBackreference: PCRE fails a backreference to a group not set, ECMA-262 matches nothing
        // 8, 4, '(?R)', IssueKind::Recursion
        [$issue->offset, $issue->length, $issue->construct, $issue->kind, $issue->reason];
    }
}
```

`IssueKind` is stable, to decide on; `reason` is for people. Recursion, conditionals, backtracking verbs, `\G`,
`\K`, `\X`, `\C`, callouts, branch resets, duplicate names, a backreference under `i` to letters or to a group that may not
be set, and atomic groups, possessive repeats or backreferences inside a lookbehind (ECMA-262 reads it
backwards) are refused. `(?a:…)` and `(?r:…)` are refused too. Without `u` PCRE reads bytes, so whatever can take one byte of a character (`.`, `[^a]`,
`\W`, a byte above 0x7F) is refused too: add `u`, or pass `assumeUtf8: true` to read the pattern as if it had it.
`modifiers: true` writes letters under `i` as ES2025 `(?i:…)` groups.

The other way, a pattern from JavaScript or a JSON Schema, as `RegExp` takes it with its flags:

```php
(new Translator())->toPcre('^\d+$');                    // /^[0-9]+$/Du: PHP's u would make \d Unicode
(new Translator())->toPcre('^[a-z]+$', 'i')->matches('ABC');   // true
(new Translator())->toPcre('(a)?b\1')->matches('b');           // true, as in JavaScript: (a)?b(?(1)\g{1})
```

\d, \w, \s, \b, `.`, `^` and `$` are written as ECMA-262 has them, `i` as the cases ECMA-262 matches (simple
case folding with `u`, upper case without), and a backreference to a group not set matches nothing, as in
JavaScript. A pattern `RegExp` refuses throws `InvalidPatternException`; what PCRE cannot do throws
`UntranslatableException`, with the same `Issue`s: a backreference to a group in a repeat (ECMA-262 clears it
at each round, PCRE keeps it), a lookbehind PCRE cannot take, `\p{…}` PCRE does not know, a group name beyond
ASCII, the set operations of `v`, Annex B syntax and, without `u`, what takes half a character beyond U+FFFF.

Checked by running both engines: `Ecma262\DifferentialTest` translates the patterns of both corpora and has Node
run each on the subjects of the PCRE2 test suite and on generated strings, each also with a line break, a letter
beyond ASCII and a character beyond U+FFFF around it — 2 490 patterns and 200 000 subjects, with no difference.
The other way, the same patterns read as ECMA-262 with and without `u`: 6 500 translated, 400 000 subjects, and
every pattern `RegExp` refuses refused too; the only differences are characters of a newer Unicode version.
Unicode properties written as `\p{…}` use the engine's Unicode version, which may be newer than PCRE's.

## Python, Go, Rust and JavaScript

A pattern written for the regular expressions of another language, matching the same strings at the same places:

```php
use EugeneErg\RegularExpression\Transpile\{Dialect, Transpiler};

$transpilation = (new Transpiler())->transpile(RegularExpression::fromPattern('/^(?<id>\d++)-\w+$/D'), Dialect::Python);
$transpilation->pattern;   // ^(?P<id>(?>[0-9]+))-[0-9A-Z_a-z]+\Z
$transpilation->code;      // re.compile(r'^(?P<id>(?>[0-9]+))-[0-9A-Z_a-z]+\Z')
$transpilation->notes;     // ['Find with search(): …', 'Python 3.11 or later: …']

(new Transpiler())->transpile(RegularExpression::fromPattern('/^\d++$/D'), Dialect::Go)->code;   // regexp.MustCompile(`^\d+\z`)
```

What the languages read otherwise is written out: `\d` and `\w` are Unicode in Python and Rust and ASCII in Go, `$`
is the very end in Go and Rust, `(?i)` folds other letters, `\B` does not match an empty string in Python before 3.14.
What a language does not have is refused, all of it at once, with an `UntranslatableException` as for
[ECMA-262](#ecmascript-javascript-and-json-schema):

- **Python** has nearly all of PCRE but recursion, verbs, `\G` and `\K`; a lookbehind of several widths becomes several,
  `(?(?=a)…|…)` two branches.
- **Go** and **Rust** have no lookarounds and no backreferences. They have nothing atomic either: `a++b` is written `a+b`
  where that is [proven](#comparing-patterns) to match the same, and refused where it is not (`a++ab`).
  `$` without `D` is `\n?\z` at the end of a pattern, and the match takes the line break; `$notes` says so.

A pattern without `u` that takes parts of characters, as `.` does, is read as one of characters, `\d`, `\w` and `\s`
staying ASCII; `$assumedUtf8` says so, and `new Transpiler(assumeUtf8: false)` refuses it.

Checked by running the engines: `Transpile\DifferentialTest` translates the patterns of both corpora and has Python, Go
and Rust find each in the subjects of the PCRE2 test suite and in generated strings: the same matches, places and
groups. `vendor/bin/regex transpile '/^\d++$/D' --to=go --code` does it from the command line.

## Patterns from users

A filter in an admin panel, a rule of an alert: a pattern somebody typed may be mistaken, and may be made to keep the
server busy. `Guard\PatternGuard` takes it or says what is wrong:

```php
use EugeneErg\RegularExpression\Guard\{PatternGuard, RejectedPatternException};

$guard = new PatternGuard(delimited: false, modifiers: 'iu', maxLength: 200);

try {
    $regex = $guard->accept($filter);      // a RegularExpression
} catch (RejectedPatternException $exception) {
    $exception->rejection->reason;         // Reason::ReDoS, Reason::Invalid …: stable, to decide on
    $exception->getMessage();              // The pattern can take too long on some texts because of (a+)+; (a+)++ avoids it.
}

$guard->check($filter);                    // the Rejection, or null
```

It refuses what PCRE does not compile, what is too long, modifiers not allowed, a pattern PCRE gives up on for a text of
`textLength` bytes, 1,000 if not said, and, unless `advanced: true`, recursion, verbs, callouts, start options and `\C`. The pattern it
gives is matched without PCRE's JIT, `(*NO_JIT)`: errors in it let a pattern made for them write past PCRE's memory, one of
them in every release before PCRE2 10.49, and PHP brings 10.44 or older (`jit: true` keeps the JIT). No check finds
every slow pattern: match with `$regex->matches()`, which throws where PCRE gives up, and texts of a bounded length.

In a form, as a constraint of Symfony's validator or a rule of Laravel's:

```php
use EugeneErg\RegularExpression\Symfony\ValidPattern;

#[ValidPattern(delimited: false, maxLength: 200)]
public string $filter;
```

```php
use EugeneErg\RegularExpression\Laravel\ValidPattern;

'filter' => ['required', new ValidPattern(new PatternGuard(delimited: false))],
```

## Command line

`vendor/bin/regex` does it for one pattern, with no analyser:

```bash
vendor/bin/regex lint '/^[A-z]+$/'           # errors and likely mistakes; --all adds the notes, --json
vendor/bin/regex format '/^(?:a+|b+)$/' --comments   # laid out over lines, each in words
vendor/bin/regex explain '/^(?<y>\d{4})$/'   # in plain English
vendor/bin/regex diagram '/a|b+/' > pattern.svg   # a railroad diagram
vendor/bin/regex optimize '/[0-9][0-9]+/'    # /\d\d+/ and what changed
vendor/bin/regex compare '/^\d+$/' '/^\d+$/D'   # not the same: "0\n"; --no-groups
vendor/bin/regex transpile '/^\d+$/D' --to=go  # javascript, python, go or rust; --code
vendor/bin/regex lsp                         # the language server for editors
vendor/bin/regex mcp                         # the server for coding agents
vendor/bin/regex generate '/[A-Z]{2}\d{3}/' --count=5 --seed=1   # --not, --containing, --min, --max
vendor/bin/regex redos '/^(a+)+$/'           # the input PCRE gives up on
vendor/bin/regex pcre '/(*pla:a)b/'          # the PCRE2 release each piece needs
```

`-` reads the pattern from the input. The exit code is 1 when `lint` finds an error or a likely mistake or `redos`
a vulnerability or `compare` a difference, 2 for a pattern PCRE does not compile or a comparison that cannot be
decided — for scripts and CI.

`scan` checks the patterns of a whole codebase, still with no analyser. It reads the code with `nikic/php-parser` 5,
which PHPStan, Psalm and Rector already bring: `composer require --dev nikic/php-parser` otherwise. The patterns are
those given to

- `preg_*`, `filter_var()` with `FILTER_VALIDATE_REGEXP`, `RegexIterator`, and this library;
- composer/pcre, nette/utils, spatie/regex, the strings of Laravel (`Str`, `Str::of()`) and Symfony, Symfony's Finder;
- PHPUnit, Pest, webmozart/assert, beberlei/assert, Respect\Validation and eugene-erg/assert;
- Laravel's routes and validation rules, Symfony's `Regex` constraint and route requirements;
- calls of your own, named: `--call='App\Str::matches#1'`, `#1` when the pattern is the second argument.

```bash
vendor/bin/regex scan src config          # file:line: message [rule]; vendor/ and dot directories are skipped
vendor/bin/regex scan src --all           # the notes too; --no-redos leaves out the ReDoS search
vendor/bin/regex scan . --exclude=tests    # but the directories and files of that name; also src/Legacy or *Test.php
vendor/bin/regex scan src --format=github # annotations on the lines of a pull request, in GitHub Actions
```

| `--format=` | for |
|---|---|
| `text`, `json` | people and scripts |
| `github` | annotations of GitHub Actions |
| `sarif` | GitHub's code scanning (`github/codeql-action/upload-sarif`) and other services that take SARIF 2.1.0 |
| `gitlab` | Code Quality of GitLab: `artifacts: reports: codequality:` |
| `checkstyle`, `junit` | Jenkins, reviewdog, IDEs, test reports |

In a project that has findings already, keep them and be told of the new ones only:

```bash
vendor/bin/regex scan src --write-baseline=regex-baseline.json   # once; commit the file
vendor/bin/regex scan src --baseline=regex-baseline.json         # lines may move, findings are still known
```

It exits with 1 when it finds an error or a likely mistake, not for notes, and with 2 when a file does not parse.

A pattern is read where it is written: in the call, a constant of any file scanned, a private property never written, a variable written once, an array walked by
`foreach`, and what is put together of these. Of `'/^' . preg_quote($name, '/') . '[A-z]/'` all is read but the name, which
is shown as `…`: only what holds whatever it is is reported. The calls whose pattern is known only at run time are counted, and
`--unread` lists them; in those `preg_quote($value)` without the delimiter, which a value with a `/` breaks, is still
found (`quote.delimiter`). PHPStan and Psalm, which know the types, read more.

A call that asks only whether a pattern matches is asked too whether it can say no: `preg_match('/[0-9]*/', $code)`
matches every string (`test.always`, by proof), `preg_match('/^admin|root$/', $name)` takes `administrator`.

A finding that is meant to be is left out by a comment on its line or the one above: `// @regex-ignore`, or
`// @regex-ignore class.single, redos` for these codes only.

## In the editor

`vendor/bin/regex lsp` is a language server: an editor that speaks the
[Language Server Protocol](https://microsoft.github.io/language-server-protocol/) shows, as you write PHP,

- the findings of the [linter](#linting-and-optimizing) and [ReDoS](#redos) under the very characters they are about,
  patterns that do not compile, and replacements that name a group the pattern has not;
- on hover, the pattern [in words](#explaining), with strings it matches and strings it does not;
- as quick fixes, the fixes of the linter, and "Simplify" where the shorter pattern is
  [proven](#comparing-patterns) to match the same;
- as you type, what may follow: escapes after `\`, properties in `\p{`, classes in `[:`, groups after `(?`, the names of the
  pattern's own groups in `\k<` and `(?&`, modifiers after the closing delimiter, each with what it means.

It looks where [`regex scan`](#command-line) does; `calls` in the options names calls of your own.
Nothing leaves the machine. It needs `composer require --dev nikic/php-parser`.

**PhpStorm**: install the free plugin [LSP4IJ](https://plugins.jetbrains.com/plugin/23257-lsp4ij), then
add a language server with **+** in its settings: the command `php $PROJECT_DIR$/vendor/bin/regex lsp`, and in
*Mappings*, *File name patterns*, `*.php` with the language id `php`.

The configurations below start the server of the project the editor was opened in.

**Neovim** 0.11 and later:

```lua
vim.lsp.config('regex', {
  cmd = { 'vendor/bin/regex', 'lsp' },
  filetypes = { 'php' },
  root_markers = { 'composer.json' },
})
vim.lsp.enable('regex')
```

**Helix**, `.helix/languages.toml` — name the servers you have already as well:

```toml
[language-server.regex]
command = "vendor/bin/regex"
args = ["lsp"]

[[language]]
name = "php"
language-servers = ["intelephense", "regex"]
```

**Sublime Text**, the settings of the package LSP:

```json
{"clients": {"regex": {"enabled": true, "command": ["vendor/bin/regex", "lsp"], "selector": "source.php"}}}
```

**VS Code** starts a language server only from an extension, and there is none for this one yet. An extension that
starts any server, such as [Generic LSP Client](https://github.com/llllvvuu/vscode-glspc), takes the command
`vendor/bin/regex lsp` for PHP files in its settings.

The settings go in the initialization options; these are the defaults:

```json
{"lintSimplifications": true, "lintWithout": [], "reDoS": true, "reDoSSeconds": 0.3, "calls": []}
```

## For coding agents

`vendor/bin/regex mcp` is a server of the [Model Context Protocol](https://modelcontextprotocol.io): an agent that
writes PHP asks it instead of guessing what a pattern does.

| Tool | Answers |
|---|---|
| `regex_check` | does PHP compile it, likely mistakes with fixes, strings that make PCRE give up |
| `regex_test` | what it matches in the strings given, with groups and offsets |
| `regex_compare` | do two patterns match the same: [proven](#comparing-patterns), or the shortest string that tells them apart |
| `regex_examples` | strings it matches and near misses, for understanding it or for a test |
| `regex_explain` | the pattern in plain English |
| `regex_simplify` | the same pattern shorter |
| `regex_format` | a long pattern over lines, each in words |
| `regex_transpile` | the pattern [for JavaScript, Python, Go or Rust](#python-go-rust-and-javascript) |
| `regex_from_javascript` | a pattern of JavaScript, JSON Schema or OpenAPI for PHP |

The tools read no files, change nothing and use no network. **Claude Code**, in the project:

```bash
claude mcp add --scope project regex -- php vendor/bin/regex mcp
```

Other clients (Cursor, Claude Desktop) take the same command in their configuration; one that does not
start it in the project needs the full path:

```json
{"mcpServers": {"regex": {"command": "php", "args": ["/path/to/project/vendor/bin/regex", "mcp"]}}}
```

It speaks revision 2026-07-28 of the protocol and those with a handshake before it, over stdio.

## PHPStan

The package has a PHPStan extension; with `phpstan/extension-installer` it is on by itself, otherwise
include `vendor/eugene-erg/regular-expression/extension.neon`. For patterns written as constant strings:

```php
$m = RegularExpression::fromPattern('/(?<user>\w+)@(?<host>[\w.]+)/')->match($email);

$m?->group('user');   // string|null — and string once $m is not null: the group takes part in every match
$m?->group('hots');   // error: /(?<user>\w+)@(?<host>[\w.]+)/ has no group "hots"; its groups are 0, 1 "user", 2 "host".
new RegularExpression('(');               // error: Invalid regular expression: … missing closing parenthesis at offset 1.
RegularExpression::fromPattern('/^(a+)+$/');   // error: … can backtrack without end (exponential ReDoS) at (a+)+ …
```

- `match()`, `matchAll()`, `group()`, `capture()`, `has()` and an untyped `replace()` callback parameter get
  types that know the groups: `string` for a group in every match, `string|null` for an optional one.
  A pattern built by `template()` of constants, its parts included, and `prefixed()` are known too.
- The patterns given to `preg_*()` and to [other libraries](#command-line) are checked too: likely mistakes, ReDoS, the
  references of a replacement, `preg_quote()` without the delimiter. Calls of your own are named in
  `parameters: regularExpression: {calls: ['App\Str::matches#1']}`; off with `preg: false`.

  ```php
  preg_match('/^[A-z]+$/', $name);              // the range A-z takes the punctuation between letters and digits too
  preg_replace('/(\w+)/', '$10', $text);        // $10 is a group the pattern does not have … write ${1}0
  preg_replace('/(?<y>\d+)/', '${y}', $text);   // put in as it is written: a replacement takes groups by number only
  ```
- The ReDoS check runs the patterns through PCRE at analysis (1 s each at most). Switch it off or give it
  more time: `parameters: regularExpression: {reDoS: false, reDoSSeconds: 1.0}`.

### Patterns of Laravel, Symfony and Assert

Frameworks and validation libraries keep patterns in plain strings, where nothing tells PHPStan they are patterns. The extension knows
where to look, and checks them as it checks its own — compiling, lint, ReDoS:

```php
Route::get('/code/{code}', …)->where('code', '[A-z]+');
// error: Laravel route where() for {code} [A-z]+: the range A-z takes the punctuation between letters and digits too, …
$request->validate(['email' => 'required|regex:/^[jpg|png]$/D']);
// error: Laravel validation rule regex /^[jpg: Laravel splits the rules of a field at every |; … write the rules as an array.
#[Assert\Regex('/^(/')]
// error: Symfony Regex constraint /^(/: invalid regular expression: … missing closing parenthesis at offset 2.
#[Route('/user/{x}', requirements: ['x' => 'a\bb'])]
// error: Symfony route requirement for {x} a\bb: \b between a and b is never true: this never matches, at \b.
Assert::key('code')->regex('/^(a+)+$/');
// error: Assert regex rule /^(a+)+$/: can backtrack without end (exponential ReDoS): …
```

- Laravel: `where()` of a route, `Route::pattern()` and `patterns()`, `regex:` and `not_regex:` rules — split at `|`
  as Laravel splits a field's rules given as a string.
- Symfony: the `Regex` constraint (attribute or `new`), the `requirements` of a route attribute.
- [eugene-erg/assert](https://github.com/EugeneErg/Assert): `Assert::regex()`, `regex()` in a rule chain, the
  `#[Regex]` attribute. A pattern that is not a constant string, such as `Assert::ref(…)`, is left alone.
- A route's part is checked as the router compiles it: anchored, with `sDu`.
- The frameworks need not be installed with this package, nor this package know their versions: their classes
  are known by name. Off with `parameters: regularExpression: {frameworks: false}`.

## Psalm

The same checks run in Psalm: patterns that do not compile, ReDoS, what the linter finds, the patterns given to
`preg_*()` and [other libraries](#command-line), their replacements, and the patterns of Laravel and Symfony.

```bash
vendor/bin/psalm-plugin enable eugene-erg/regular-expression
```

or in `psalm.xml`, with the settings of the PHPStan extension, all optional:

```xml
<plugins>
    <pluginClass class="EugeneErg\RegularExpression\Psalm\Plugin">
        <reDoS>true</reDoS>
        <reDoSSeconds>1.0</reDoSSeconds>
        <lint>true</lint>
        <lintSimplifications>false</lintSimplifications>
        <lintWithout>class.single, alternation.characters</lintWithout>
        <calls>App\Str::matches#1</calls>
        <preg>true</preg>
        <frameworks>true</frameworks>
    </pluginClass>
</plugins>
```

The issues are `InvalidRegularExpression`, `RegularExpressionReDoS`, `RegularExpressionLint` and
`UnknownRegularExpressionGroup`, to suppress or set to `info` as any other.

The groups are typed as in PHPStan: for Psalm, `RegularExpression` and `MatchResult` take the pattern as a
template, `RegularExpression<'/(?<user>\w+)@/'>`, which `match()` and `matchAll()` carry on, so `group('user')`
is `string` and an optional group `string|null`. `RegularExpression` alone still means any pattern. The callback
of `replace()` gets the same `MatchResult<…>`, whether its parameter is untyped or typed `MatchResult`.

## Rector

Two Rector rules rewrite the patterns written in the code:

```php
use EugeneErg\RegularExpression\Rector\LiteralPregToStringFunctionRector;
use EugeneErg\RegularExpression\Rector\OptimizeRegularExpressionRector;

return RectorConfig::configure()->withRules([
    OptimizeRegularExpressionRector::class,
    LiteralPregToStringFunctionRector::class,
]);
```

- `OptimizeRegularExpressionRector` writes literal patterns as `optimize()` does — in `preg_*` calls,
  `RegularExpression::fromPattern()` and `new RegularExpression()`:

  ```diff
  -if (preg_match('/^[0-9]+\-[0-9]+$/', $range)) {
  +if (preg_match('/^\d+-\d+$/', $range)) {
  ```

  Every rewrite is one PCRE matches the same on; patterns built from variables or constants are left alone.
- `LiteralPregToStringFunctionRector` takes the regular expression out of plain text: `preg_replace('/, /', '; ', $s)`
  → `str_replace(', ', '; ', $s)`, `/…/i` on ASCII → `str_ireplace()`, `preg_split('/::/', $s)` → `explode('::', $s)`.
  Only where nothing can differ: no `u`, a replacement without `$` or `\`, no limit, no flags.

## Explaining

`Explain\Explainer` reads the pattern out in plain English, one part per line:

```php
echo (new EugeneErg\RegularExpression\Explain\Explainer())->explain($re);
// - group 1 "year":
//   - a digit — 4 times
// - "-"
// - optional group 2:
//   - a digit — 2 times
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
  `normalize()` gives it back with the original delimiter and modifiers.
- Lengths are in characters (bytes without `u`). Backreferences and recursion count as 0 to unlimited;
  `\K` and `(*ACCEPT)` are not taken into account.
- `{,3}` and spaces inside braces are quantifiers since PCRE2 10.43 and text before: the installed version
  decides, or pass one: `syntaxTree('10.43')`.

### As a diagram

`Diagram\Diagram` draws a railroad diagram: a string matches when it goes from the left end to the right.

```php
use EugeneErg\RegularExpression\Diagram\Diagram;

file_put_contents('date.svg', (new Diagram())->svg(RegularExpression::fromPattern('/^(?<year>\d{4})-(\d\d)?$/D')));
```

```bash
vendor/bin/regex diagram '/^(?<year>\d{4})-(\d\d)?$/D' > date.svg
```

![start, group 1 "year" of four digits, a hyphen, group 2 of two digits that may be left out, end](https://eugeneerg.github.io/docs/regex/diagram.svg)

One SVG file with no scripts, for a page, a README or a review; dark where the reader's system is. Every construct
of PCRE2 has a shape; a box says in words what it takes when it is pointed at. A long pattern goes on in the
next row, `new Diagram(width: 700)` sooner.

## Laying a pattern out

A long pattern over lines, with the `x` modifier, and in words beside it if asked:

```php
use EugeneErg\RegularExpression\Format\Formatter;

echo (new Formatter(comments: true))->format(RegularExpression::fromPattern('/^(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)(?:\.(?!$)|$)){4}$/D'));
```

```
/
    ^                   # the start of the string
    (?:                 # group — 4 times
        (?:             # group
              25[0-5]   # "25", a character from "0"–"5"
            | 2[0-4]\d  # "2", a character from "0"–"4", a digit
            | 1?\d?\d   # "1" — optional, a digit — optional, a digit
        )
        (?:             # group
                \.
                (?!$)   # not followed by: the end of the string, or before a line break at its end
            | $         # the end of the string, or before a line break at its end
        )
    ){4}
    $                   # the end of the string, or before a line break at its end
/Dx
```

What is laid out is read again and has to give the same syntax tree, or the pattern is given back as it was. Its own
comments are kept, and none are added to them; `\x41` and `(?P<n>` stay as they are written. `width: 60`, `indent: 4` and
`margin: 0`, for a pattern inside code. On the command line `vendor/bin/regex format '/…/' --comments`; in an editor, an
action on the pattern.

## Upgrading from 2.x

3.0 takes the tools out of the pattern: each is a class that takes it. See [UPGRADE.md](UPGRADE.md) for every
method; in short:

| 2.x | 3.0 |
|---|---|
| `$re->generate()`, `generateContaining()`, `generateNonMatching()`, `generateMany()` | `(new StringGenerator())->generate($re)` and the same names |
| `$re->lint()` | `Linter::default()->lint($re)` |
| `$re->optimize()` | `Optimizer::default()->optimize($re)` |
| `$re->findReDoS()` | `(new ReDoS\Detector())->find($re)` |
| `$re->explain()` | `(new Explain\Explainer())->explain($re)` |
| `$re->pcreRequirements()`, `minimumPcreVersion()` | `(new Pcre\Requirements())->of($re)`, `->minimum($re)` |

## Upgrading from 1.x

| 1.x | 2.0 |
|---|---|
| `new RegularExpression('/', 'a', '/', RegularExpression::PCRE_CASELESS)` | `new RegularExpression('a', 'i')` |
| `RegularExpression::fromString($text)` | `RegularExpression::literal($text)` |
| `match()`, `matchOffsetCapture()` → array | `match()` → `MatchResult` or null |
| `matchAll()`, `matchOffsetCaptureAll()` | `matchAll()` → `list<MatchResult>` |
| `replace()`, `replaceCallback()`, `multiReplace…()` → `ResultCount` | `replace($subject, string\|callable)` → string or array, `count:` by reference |
| `grep(new Strings(...))` | `filter([...])` |
| `splitOffsetCapture()` → `OffsetCapture` | `splitWithOffsets()` → `Capture` (`text`, `offset`) |
| `RegularExpressionInformation::fromPattern($p)->getGroups()` | `RegularExpression::fromPattern($p)->groups()` (`minLength()`, `maxLength()`, `syntaxTree()`, `normalize()`) |
| `$info->generate($generator, $min, $max)` | `$generator->generate($re, $min, $max)` (3.0) |
| `Strings`, `Callables`, `ResultCount`, `ResultsCount` | plain arrays and strings |
| a `preg_*` error: `[]`, `null` or an exception | always `RegularExpressionException` |

## Development

```bash
composer check   # pint, phpstan (level max), phpunit
```
