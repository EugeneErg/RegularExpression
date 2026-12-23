<?php

declare(strict_types=1);

// What is found in the patterns collected, and whether PCRE gives up on each input: find.php <directory> [php-regex]

use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use PHPRegex\Redos\RedosAnalyzer;

require __DIR__ . '/../../vendor/autoload.php';

$givesUp = static function (string $pattern, string $subject): bool {
    $pattern = ltrim($pattern);

    // as PHP runs it, and without the JIT
    return @preg_match($pattern, $subject) === false && preg_last_error() !== PREG_INTERNAL_ERROR
        || @preg_match($pattern[0] . '(*NO_JIT)' . substr($pattern, 1), $subject) === false && preg_last_error() !== PREG_INTERNAL_ERROR;
};
$ours = [];
$count = $confirmed = $likely = 0;

foreach (file($argv[1] . '/patterns.jsonl') as $line) {
    $pattern = base64_decode(json_decode($line, true)['pattern'], true);

    try {
        $found = (new Detector())->find(RegularExpression::fromPattern($pattern), 1.0);
    } catch (RegularExpressionException) {
        continue;
    }

    ++$count;

    if ($found !== []) {
        $ours[$pattern] = true;
        $confirmed += $givesUp($pattern, $found[0]->attack) ? 1 : 0;
        $likely += min(array_column($found, 'shortest')) <= 1000 ? 1 : 0;
    }
}

printf("%d patterns\nthis library: %d with an input, PCRE gives up on %d; %d need 1,000 bytes or less\n", $count, count($ours), $confirmed, $likely);

if (!isset($argv[2])) {
    exit;
}

$source = $argv[2] . '/src/';
spl_autoload_register(static function (string $class) use ($source): void {
    $file = $source . strtr(substr($class, 9), '\\', '/') . '.php';

    if (str_starts_with($class, 'PHPRegex\\') && is_file($file)) {
        require $file;
    }
});
array_map(static fn (string $file) => require $file, glob($source . '*/functions.php'));
$inputs = $confirmed = $both = 0;

foreach (file($argv[1] . '/patterns.jsonl') as $line) {
    $pattern = base64_decode(json_decode($line, true)['pattern'], true);

    try {
        $witness = (new RedosAnalyzer())->analyze($pattern)->witness;
    } catch (Throwable) {
        continue;
    }

    if ($witness === null) {
        continue;
    }

    ++$inputs;

    foreach ([32, 128, 512, 2048, 4096] as $times) {
        $subject = $witness->build($times);
        $start = hrtime(true);

        if (strlen($subject) > 40_000) {
            break;
        }

        if ($givesUp($pattern, $subject)) {
            ++$confirmed;
            $both += isset($ours[$pattern]) ? 1 : 0;

            break;
        }

        if (hrtime(true) - $start > 300_000_000) {
            break;
        }
    }
}

printf("PHPRegex: %d with an input, PCRE gives up on %d; %d of these found by this library\n", $inputs, $confirmed, $both);
