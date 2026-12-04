<?php

// Prints the line numbers of the patterns of the PCRE2 test suite that some subject of the suite
// matches as a whole: the patterns a generator can find a string for.

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use EugeneErg\RegularExpression\RegularExpression;

ini_set('pcre.jit', '0');

foreach (file(__DIR__ . '/../../tests/Fixtures/pcre2-testdata.jsonl') ?: [] as $index => $line) {
    $data = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $pattern = $data['pattern']['t'] ?? base64_decode($data['pattern']['b'], true);

    if (@preg_match("\x01" . $pattern . "\x01" . $data['flags'], '') === false) {
        continue;
    }

    $tree = (new RegularExpression($pattern, $data['flags'], "\x01"))->syntaxTree();
    $whole = "\x01" . implode('', array_map(strval(...), $tree->options)) . '\\A(?:' . $tree->body . ")\\z\x01" . $data['flags'];

    foreach ($data['subjects'] as $subject) {
        if (@preg_match($whole, $subject['t'] ?? base64_decode($subject['b'], true)) === 1) {
            echo $index, "\n";

            break;
        }
    }
}
