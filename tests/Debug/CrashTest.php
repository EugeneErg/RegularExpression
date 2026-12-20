<?php

declare(strict_types=1);

namespace Tests\Debug;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const PHP_BINARY;

/**
 * Temporary: runs crash.php in a child PHP, with and without JIT, and shows what it printed.
 *
 * @internal
 */
final class CrashTest extends TestCase
{
    #[Test]
    public function shows(): void
    {
        $report = [];

        foreach (['1', '0'] as $jit) {
            exec('CRASH_PATTERN=' . escapeshellarg('/(?:(a)((?1(2)))++X|k)/') . ' ' . PHP_BINARY . ' -d pcre.jit=' . $jit . ' ' . escapeshellarg(__DIR__ . '/crash.php') . ' 2>&1', $output, $status);
            $report[] = 'jit=' . $jit . ' status=' . $status . "\n" . implode("\n", $output);
            $output = [];
        }

        self::fail(implode("\n\n", $report));
    }
}
