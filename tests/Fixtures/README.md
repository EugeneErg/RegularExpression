# pcre2-testdata.jsonl

The patterns of the PCRE2 test suite (`testdata/testinput*` of
[PCRE2Project/pcre2](https://github.com/PCRE2Project/pcre2), 10.50-DEV, commit 094dc28) whose options PHP can
express, each with the subject lines that follow it there. One JSON object per line:
`{"pattern": …, "flags": "…", "subjects": [ … ]}`; a string is `{"t": "text"}`, or `{"b": "base64"}` when it is
not UTF-8.

`PcreConformanceTest` reads every pattern the installed PCRE compiles and checks the syntax tree against PCRE
itself: the groups, and that the pattern written back from the tree matches the same as the original.

PCRE2's licence (LICENCE.md) says the data in its testdata directory is not copyrighted and is in the
public domain.

# pcre2-10.42-rejects.txt

The line numbers (from 0) of the patterns above that PCRE2 10.42, the one PHP 8.3 bundles, does not compile (a compilation warning; a match that fails is not counted).
`PatternAnalysisTest` checks `minimumPcreVersion()` against it on any PCRE: a pattern 10.42 compiles needs
nothing newer, and one it rejects but the installed PCRE compiles needs something newer.

# simplest.jsonl

What `StringGenerator::simplest()` gives for each pattern of `benchmarks/generators/corpus/corpus.jsonl`: one
JSON object per line, `{"pattern": …, "simplest": …}`, `"hex"` in its place when the string is not UTF-8, or
`"none": true` when no string is found. `SimplestTest` holds the method to it: the string of a pattern must not
change within a major release. A change to it is a breaking change, not a fixture to write again.
