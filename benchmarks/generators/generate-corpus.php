<?php

// php generate-corpus.php <generator> <line>: one string for a pattern of corpus/corpus.jsonl, printed as
// "<line> whole|partial|nomatch|error <microseconds>". "whole": the pattern matches all of it; "partial": the
// pattern finds a match in it, as preg_match() searches. This library makes a string matched as a whole,
// and when there is none (a lookahead at the end wants text after the match) one with a match in it.

declare(strict_types=1);

[, $which, $line] = $argv;
ini_set('memory_limit', '512M');

$file = new SplFileObject(__DIR__ . '/corpus/corpus.jsonl');
$file->seek((int) $line);
$pattern = json_decode((string) $file->current(), true, flags: JSON_THROW_ON_ERROR)['pattern'];

require __DIR__ . '/../../vendor/autoload.php';

if (!in_array($which, ['ours', 'faker'], true)) {
    require __DIR__ . '/vendor/autoload.php';
}

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use Faker\Provider\Base;
use PHPRegex\Generator\SampleGenerator;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReverseRegex\Generator\Scope;
use ReverseRegex\Lexer;
use ReverseRegex\Parser;
use ReverseRegex\Random\MersenneRandom;

mt_srand(1);

try {
    $regex = RegularExpression::fromPattern($pattern);
    $body = $regex->pattern;
    $start = hrtime(true);
    $string = match ($which) {
        'ours' => (static function () use ($regex): string {
            $generator = new StringGenerator(randomizer: new Randomizer(new Mt19937(1)));

            try {
                return $regex->generate(generator: $generator);
            } catch (RegularExpressionException) {
                return $regex->generateContaining(generator: $generator);
            }
        })(),
        'phpregex' => (new SampleGenerator(seed: 1))->generate($pattern),
        'reverse' => (static function () use ($body): string {
            $result = '';
            (new Parser(new Lexer($body), new Scope(), new Scope()))
                ->parse()->getResult()->generate($result, new MersenneRandom(1));

            return $result;
        })(),
        'regrev' => RegRev\RegRev::generate($body),
        'faker' => Base::regexify($pattern),
    };
    $microseconds = (int) ((hrtime(true) - $start) / 1000);
} catch (Throwable) {
    echo $line . " error 0\n";

    exit;
}

$tree = $regex->syntaxTree();
$whole = "\x01" . implode('', array_map(strval(...), $tree->options)) . '\\A(?:' . $tree->body . ")\\z\x01" . $regex->modifiers;

// one write: the processes run side by side and share the output
echo $line . match (true) {
    @preg_match($whole, $string) === 1 => ' whole',
    @preg_match($pattern, $string) === 1 => ' partial',
    default => ' nomatch',
} . ' ' . $microseconds . "\n";
