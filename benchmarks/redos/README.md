# ReDoS on the patterns of real projects

What each detector finds in the patterns given to `preg_*()` and other calls in 27 open-source projects, and what PCRE
says of it: an input counts when `preg_match()` gives up on it with the default backtrack limit, as PHP runs it or without the JIT.

```bash
./collect.sh /tmp/redos                       # clones each project, keeps its patterns: patterns.jsonl
php find.php /tmp/redos                       # this library
php find.php /tmp/redos /path/to/php-regex    # and PHPRegex, from a checkout of its repository
```

On 22 December 2026, 10,403 different patterns, of which 10,375 compile here (PHP 8.3, PCRE2 10.42):

| | This library | PHPRegex, commit 43acded |
|---|---:|---:|
| Reported with an input | 600 | 683 |
| Of these PCRE gives up on the input | **600** | 503 |

490 patterns are in both. PHPRegex reads the pattern alone unless its confirmed mode is asked for, and its inputs were tried
with up to 4,096 repeats; the others can need more. It reports 275 patterns more without an input. No pattern reported
by this library is one it calls safe.
