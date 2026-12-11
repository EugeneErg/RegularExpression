<?php

declare(strict_types=1);

namespace Tests\Cli;

use EugeneErg\RegularExpression\Cli\Application;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_column;
use function array_unique;
use function array_values;
use function fopen;
use function json_decode;
use function rewind;
use function stream_get_contents;

use const JSON_THROW_ON_ERROR;

/**
 * @internal
 */
final class ScannerTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/data/scan';

    /**
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private static function execute(array $arguments): array
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);

        $exit = (new Application($output, $errors))->run(['scan', ...$arguments]);
        rewind($output);
        rewind($errors);

        return [$exit, (string) stream_get_contents($output), (string) stream_get_contents($errors)];
    }

    /**
     * @param list<string> $arguments
     *
     * @return list<array{file: string, line: int, kind: string, message: string}>
     */
    private static function reports(array $arguments): array
    {
        [, $output] = self::execute([...$arguments, '--json']);

        $decoded = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsList($decoded);
        $reports = [];

        foreach ($decoded as $report) {
            self::assertIsArray($report);
            self::assertArrayHasKey('file', $report);
            self::assertArrayHasKey('line', $report);
            self::assertArrayHasKey('kind', $report);
            self::assertArrayHasKey('message', $report);
            self::assertIsString($report['file']);
            self::assertIsInt($report['line']);
            self::assertIsString($report['kind']);
            self::assertIsString($report['message']);
            $reports[] = ['file' => $report['file'], 'line' => $report['line'], 'kind' => $report['kind'], 'message' => $report['message']];
        }

        return $reports;
    }

    #[Test]
    public function findsPatternsWhereverTheCodeKeepsThem(): void
    {
        $reports = self::reports([self::DIRECTORY . '/Patterns.php', '--seconds=0.5']);
        $found = [];

        foreach ($reports as $report) {
            $found[] = [$report['line'], $report['kind']];
        }

        $this->assertSame([
            [20, 'redos'],
            [25, 'class.suspiciousRange'],
            [26, 'invalid'],
            [27, 'invalid'],
            [28, 'redos'],
            [30, 'class.suspiciousRange'],
        ], $found);
        $this->assertStringStartsWith('/[z-a]/: Invalid regular expression', $reports[3]['message']);
        $this->assertStringContainsString('Laravel route where() for {id}', $reports[5]['message']);
    }

    #[Test]
    public function readsDirectoriesButNotVendor(): void
    {
        $files = array_values(array_unique(array_column(self::reports([self::DIRECTORY, '--no-redos']), 'file')));

        $this->assertSame([self::DIRECTORY . '/Patterns.php'], $files);
        $this->assertSame([self::DIRECTORY . '/vendor/Skipped.php'], array_column(self::reports([self::DIRECTORY . '/vendor/Skipped.php']), 'file'));
    }

    #[Test]
    public function exitsWithOneOnFindings(): void
    {
        [$exit, $output] = self::execute([self::DIRECTORY, '--no-redos']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Patterns.php:25: /^[A-z]+$/: the range A-z', $output);
        $this->assertStringContainsString('[class.suspiciousRange]', $output);
    }

    #[Test]
    public function exitsWithZeroWhenClean(): void
    {
        $this->assertSame([0, "nothing found\n", ''], self::execute([self::DIRECTORY . '/sub']));
    }

    #[Test]
    public function writesJson(): void
    {
        [$exit] = self::execute([self::DIRECTORY . '/Patterns.php', '--json', '--no-redos']);

        $this->assertSame(1, $exit);
        $this->assertSame([25, 26, 27, 30], array_column(self::reports([self::DIRECTORY . '/Patterns.php', '--no-redos']), 'line'));
    }

    #[Test]
    public function writesGitHubAnnotations(): void
    {
        [, $output] = self::execute([self::DIRECTORY . '/Patterns.php', '--github', '--no-redos']);

        $this->assertStringContainsString('::error file=' . self::DIRECTORY . '/Patterns.php,line=25,title=regex class.suspiciousRange::/^[A-z]+$/', $output);
    }

    #[Test]
    public function refusesMissingPaths(): void
    {
        [$exit, , $errors] = self::execute(['/no/such/dir']);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('does not exist', $errors);
        $this->assertSame(2, self::execute([])[0]);
    }
}
