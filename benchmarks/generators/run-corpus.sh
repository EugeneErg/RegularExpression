#!/bin/sh
# Runs every generator on every pattern of corpus/corpus.jsonl, a process per pattern with a 10 s limit,
# and prints the outcomes and the median time of a string that the pattern matches.
set -e
cd "$(dirname "$0")"
[ -d vendor ] || composer install --quiet
seq 0 $(($(wc -l < corpus/corpus.jsonl) - 1)) > corpus-lines.txt

for generator in ours phpregex reverse regrev faker; do
    xargs -P 8 -I{} sh -c "timeout 10 php generate-corpus.php $generator {} || echo '{} timeout 0'" < corpus-lines.txt > "corpus-$generator.txt" 2>/dev/null
    median=$(awk '$2=="whole"||$2=="partial"{print $3}' "corpus-$generator.txt" | sort -n | awk '{a[NR]=$1} END{print a[int((NR+1)/2)]}')
    echo "$generator: $(awk '{print $2}' "corpus-$generator.txt" | sort | uniq -c | tr -s ' \n' ' ')| median ${median} µs"
done
