<?php

// php generate.php <generator> <line>: one string from one generator for one pattern of the suite,
// printed as "<line> whole", "<line> partial" (the pattern matches only a part of it), "<line> nomatch"
// or "<line> error". Generators: ours, phpregex, reverse, regrev.

declare(strict_types=1);

[, $which, $line] = $argv;
ini_set('pcre.jit', '0');
ini_set('memory_limit', '512M');

$file = new SplFileObject(__DIR__ . '/../../tests/Fixtures/pcre2-testdata.jsonl');
$file->seek((int) $line);
$data = json_decode((string) $file->current(), true, flags: JSON_THROW_ON_ERROR);
$pattern = $data['pattern']['t'] ?? base64_decode($data['pattern']['b'], true);
$flags = $data['flags'];

require __DIR__ . '/../../vendor/autoload.php';

if ($which !== 'ours') {
    require __DIR__ . '/vendor/autoload.php';
}

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use PHPRegex\Generator\SampleGenerator;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReverseRegex\Generator\Scope;
use ReverseRegex\Lexer;
use ReverseRegex\Parser;
use ReverseRegex\Random\MersenneRandom;

try {
    $string = match ($which) {
        'ours' => (new RegularExpression($pattern, $flags, "\x01"))->generate(
            generator: new StringGenerator(randomizer: new Randomizer(new Mt19937(1))),
        ),
        'phpregex' => (new SampleGenerator(seed: 1))->generate('/' . str_replace('/', '\\/', $pattern) . '/' . $flags),
        'reverse' => (static function () use ($pattern): string {
            $parser = new Parser(new Lexer($pattern), new Scope(), new Scope());
            $result = '';
            $parser->parse()->getResult()->generate($result, new MersenneRandom(1));

            return $result;
        })(),
        'regrev' => (static function () use ($pattern): string {
            mt_srand(1);

            return RegRev\RegRev::generate($pattern);
        })(),
    };
} catch (Throwable) {
    echo $line . " error\n";

    exit;
}

$tree = (new RegularExpression($pattern, $flags, "\x01"))->syntaxTree();
$whole = "\x01" . implode('', array_map(strval(...), $tree->options)) . '\\A(?:' . $tree->body . ")\\z\x01" . $flags;

// one write: the processes run side by side and share the output
echo $line . match (true) {
    @preg_match($whole, $string) === 1 => ' whole',
    @preg_match("\x01" . $pattern . "\x01" . $flags, $string) === 1 => ' partial',
    default => ' nomatch',
} . "\n";
