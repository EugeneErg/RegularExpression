# Upgrading from 2.x to 3.0

3.0 takes the tools out of the pattern. `RegularExpression` is the pattern — made, matched, read as a tree — and
each tool is a class of its own that takes it: the core knows no tool, and a tool can be given rules, passes or
a random source of your own. Nothing a 2.x method did is gone; it moved.

## Methods of `RegularExpression`

| 2.x | 3.0 |
|---|---|
| `$re->generate($min, $max, $generator)` | `$generator->generate($re, $min, $max)`, or `(new StringGenerator())->generate($re, …)` |
| `$re->generateContaining(…)` | `$generator->generateContaining($re, …)` |
| `$re->generateNonMatching(…)` | `$generator->generateNonMatching($re, …)` |
| `$re->generateMany($count, $min, $max, $matching, $generator)` | `$generator->generateMany($re, $count, $min, $max, $matching)` |
| `$re->lint($reDoSSeconds)` | `Lint\Linter::default()->lint($re, $reDoSSeconds)` |
| `$re->optimize()` | `Optimize\Optimizer::default()->optimize($re)` |
| `$re->findReDoS($seconds)` | `(new ReDoS\Detector())->find($re, $seconds)` |
| `$re->explain()` | `(new Explain\Explainer())->explain($re)` |
| `$re->pcreRequirements()` | `(new Pcre\Requirements())->of($re)` |
| `$re->minimumPcreVersion()` | `(new Pcre\Requirements())->minimum($re)` |

These stay: the constructor, `fromPattern()`, `literal()`, `quote()`, `template()`, `withModifiers()`;
`matches()`, `match()`, `matchAll()`, `replace()`, `filter()`, `split()`, `splitWithOffsets()`; `syntaxTree()`,
`groups()`, `minLength()`, `maxLength()`, `isUtf()`, `normalize()`.

## Classes that moved

| 2.x | 3.0 |
|---|---|
| `Analysis\Finding` | `Lint\Finding` |
| `Analysis\Linter` (internal) | `Lint\Linter`, public: `default()`, `rules()`, `with()`, `without()` |
| `Analysis\Optimizer` (internal) | `Optimize\Optimizer`, public: `default()`, `passes()`, `with()`, `without()` |
| `Analysis\Optimization` | `Optimize\Optimization` |
| `Analysis\ReDoSDetector` (internal) | `ReDoS\Detector`, public |
| `Analysis\Vulnerability` | `ReDoS\Vulnerability` |
| `Syntax\Explainer` (internal) | `Explain\Explainer`, public; `explainTree($tree, $modifiers)` for a tree |
| `Syntax\VersionRequirements` (internal) | `Pcre\Requirements`, public; `minimum()` added |

The `Analysis` namespace is gone. Internal helpers moved to `Syntax`: `Lengths`, `CharacterSets`, `Facts`.

## New

- `Syntax\Walker`, `Syntax\Transformer` and `Syntax\Context`: walk a tree or rebuild it, each node with its
  place — ancestors, neighbours, the options in effect, lookaround, repeat, the end of the match.
- Lint rules: `Lint\NodeRule` and `Lint\PatternRule`, given a `Lint\Check`. Write one and pass it to
  `Linter::default()->with(…)`; leave codes out with `->without('class.single', …)`.
- Optimizer passes: `Optimize\NodePass` and `Optimize\ModifierPass`, given an `Optimize\Step`. A pass that changes
  what the pattern matches is dropped by the same check against PCRE as the library's own.
- Leaving lint codes out from the tools: `regex lint` and `regex scan` take `--without=code,code`; the PHPStan
  extension and the Psalm plugin take `lintWithout`.

The PHPStan extension, the Psalm plugin, the Rector rules, the CLI and the Faker provider work as before.
