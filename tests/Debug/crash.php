<?php

declare(strict_types=1);

// Temporary: where PHP crashes on (?1(2)) of PCRE2 10.47
require __DIR__ . '/../../vendor/autoload.php';
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use Random\Engine\Mt19937;
use Random\Randomizer;

$p = (string) getenv('CRASH_PATTERN');
echo 'PCRE ', PCRE_VERSION, ' jit=', ini_get('pcre.jit'), "\n";
echo 'compile ', var_export(@preg_match($p, ''), true), "\n";

foreach (['k', 'aX', 'aaX', 'aaaX', 'aaaaX', 'a', ''] as $s) {
    echo 'match ', json_encode($s), ' ', var_export(@preg_match($p, $s), true), "\n";
}
$re = RegularExpression::fromPattern($p);
echo "tree ok\n";
$g = new StringGenerator(maxRepetition: 4, attempts: 20, randomizer: new Randomizer(new Mt19937(11)));

try {
    echo 'generate ', json_encode($g->generate($re)), "\n";
} catch (Throwable $e) {
    echo 'generate threw ', $e::class, "\n";
}

try {
    echo 'nonmatching ', json_encode($g->generateNonMatching($re)), "\n";
} catch (Throwable $e) {
    echo 'nonmatching threw ', $e::class, "\n";
}
echo "done\n";
