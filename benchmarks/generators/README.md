# Generators on the PCRE2 test suite

Asks this library and three other PHP generators for one string for each pattern of the PCRE2 test
suite that some subject of the suite matches as a whole, and checks the string with PCRE.

```bash
./run.sh
```

Result on PHP 8.3.6 with PCRE2 10.42:

| | whole | partial | no match | error |
|---|---:|---:|---:|---:|
| eugene-erg/regular-expression | 1 378 | 0 | 0 | 0 |
| php-regex/regex-generator 2.0.0-RC1 | 1 348 | 10 | 0 | 20 |
| ilario-pierbattista/reverse-regex 0.8.0 | 220 | 71 | 180 | 907 |
| niklongstone/regex-reverse 0.4.0 | 234 | 68 | 647 | 429 |

"partial": the pattern matches a part of the string, not all of it.
