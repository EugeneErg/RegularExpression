<?php

// php speed.php <generator>: the median time of one string over the corpus, the pattern read once
// and 20 strings made from it, in one process: the cost of a string once the pattern is known.

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

require __DIR__ . '/vendor/autoload.php';

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use PHPRegex\Generator\SampleGenerator;
use Random\Engine\Mt19937;
use Random\Randomizer;

ini_set('memory_limit', '1G');
$which = $argv[1];
$times = [];

foreach (file(__DIR__ . '/corpus/corpus.jsonl') ?: [] as $line) {
    $pattern = json_decode($line, true, flags: JSON_THROW_ON_ERROR)['pattern'];

    try {
        $regex = RegularExpression::fromPattern($pattern);
        $make = match ($which) {
            'ours' => (static function () use ($regex): Closure {
                $generator = new StringGenerator(randomizer: new Randomizer(new Mt19937(1)));
                $regex->generateContaining(generator: $generator);   // reads the pattern

                return static fn (): string => $regex->generateContaining(generator: $generator);
            })(),
            'phpregex' => (static function () use ($pattern): Closure {
                $generator = new SampleGenerator(seed: 1);
                $generator->generate($pattern);

                return static fn (): string => $generator->generate($pattern);
            })(),
        };
        $start = hrtime(true);

        for ($i = 0; $i < 20; ++$i) {
            $make();
        }

        $times[] = (hrtime(true) - $start) / 20 / 1000;
    } catch (Throwable) {
        continue;
    }
}

sort($times);
printf("%s: %d patterns, median %.0f µs, 90th percentile %.0f µs a string\n", $which, count($times), $times[intdiv(count($times), 2)], $times[(int) (count($times) * 0.9)]);
