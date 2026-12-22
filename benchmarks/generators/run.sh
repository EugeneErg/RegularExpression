#!/bin/sh
# Runs every generator on every pattern of the PCRE2 test suite that has a string, a process per
# pattern with a 10 s limit, and counts the outcomes.
set -e
cd "$(dirname "$0")"
[ -d vendor ] || composer install --quiet
php feasible.php > feasible.txt
echo "$(wc -l < feasible.txt) patterns"

for generator in ours phpregex reverse regrev; do
    xargs -P 8 -I{} sh -c "timeout 10 php generate.php $generator {} || echo '{} timeout'" < feasible.txt > "result-$generator.txt" 2>/dev/null
    echo "$generator: $(awk '{print $2}' "result-$generator.txt" | sort | uniq -c | tr -s ' \n' ' ')"
done
