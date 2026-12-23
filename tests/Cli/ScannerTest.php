<?php

declare(strict_types=1);

namespace Tests\Cli;

use EugeneErg\RegularExpression\Cli\Application;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SimpleXMLElement;

use function array_column;
use function array_unique;
use function array_values;
use function dirname;
use function fopen;
use function json_decode;
use function rewind;
use function stream_get_contents;
use function strlen;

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

    /**
     * @param array<SimpleXMLElement>|false|null $nodes
     *
     * @return array<SimpleXMLElement>
     */
    private static function nodes(array|false|null $nodes): array
    {
        self::assertIsArray($nodes);

        return $nodes;
    }

    private static function format(string $format): string
    {
        [$exit, $output] = self::execute([self::DIRECTORY . '/Patterns.php', '--no-redos', '--format=' . $format]);
        self::assertSame(1, $exit);

        return $output;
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
    public function leavesOutWhatIsExcluded(): void
    {
        $root = sys_get_temp_dir() . '/' . uniqid('regex-scan-', true);
        $files = ['src/A.php', 'src/Legacy/B.php', 'src/contests/C.php', 'src/tests/D.php', 'tests/E.php'];
        $directories = ['src/Legacy', 'src/contests', 'src/tests', 'src', 'tests', ''];

        foreach (array_reverse($directories) as $directory) {
            mkdir($root . '/' . $directory);
        }

        foreach ($files as $file) {
            file_put_contents($root . '/' . $file, '<?php preg_match("/(/", $x);');
        }

        $scanned = static fn (string $excluded): array => array_map(
            static fn (string $file): string => substr($file, strlen($root) + 1),
            array_column(self::reports([$root, '--no-redos', '--exclude=' . $excluded]), 'file'),
        );

        try {
            $this->assertSame($files, $scanned('test'));
            $this->assertSame(['src/A.php', 'src/Legacy/B.php', 'src/contests/C.php'], $scanned('tests'));
            $this->assertSame(['src/A.php', 'src/contests/C.php', 'src/tests/D.php', 'tests/E.php'], $scanned($root . '/src/Legacy/'));
            $this->assertSame(['src/Legacy/B.php'], $scanned('A.*,*tests'));
        } finally {
            array_map(static fn (string $file): bool => unlink($root . '/' . $file), $files);
            array_map(static fn (string $directory): bool => rmdir($root . '/' . $directory), $directories);
        }

        $this->assertSame([], self::reports([self::DIRECTORY, '--no-redos', '--exclude=Patterns.php']));
    }

    /**
     * The patterns of this library are held to what it says of those of others.
     */
    #[Test]
    public function findsNothingInThisLibrary(): void
    {
        $root = dirname(__DIR__, 2);

        $this->assertSame([], self::reports([$root . '/src', $root . '/bin/regex', $root . '/benchmarks', '--seconds=3']));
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

        $this->assertStringContainsString('::warning file=tests/Cli/data/scan/Patterns.php,line=25,title=regex class.suspiciousRange::/^[A-z]+$/', $output);
    }

    #[Test]
    public function refusesMissingPaths(): void
    {
        [$exit, , $errors] = self::execute(['/no/such/dir']);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('does not exist', $errors);
        $this->assertSame(2, self::execute([])[0]);
    }

    #[Test]
    public function writesSarif(): void
    {
        /** @var array{version: string, runs: array{array{tool: array{driver: array{rules: list<array{id: string}>}}, results: non-empty-list<array{level: string, ruleIndex: int, locations: array{array{physicalLocation: array<mixed>}}, partialFingerprints: array<string, string>}>}}} $sarif */
        $sarif = json_decode(self::format('sarif'), true, flags: JSON_THROW_ON_ERROR);
        $run = $sarif['runs'][0];

        $this->assertSame('2.1.0', $sarif['version']);
        $this->assertSame(['class.suspiciousRange', 'invalid'], array_column($run['tool']['driver']['rules'], 'id'));
        $this->assertSame(['warning', 'error', 'error', 'warning'], array_column($run['results'], 'level'));
        $this->assertSame([0, 1, 1, 0], array_column($run['results'], 'ruleIndex'));
        $this->assertSame(
            ['artifactLocation' => ['uri' => 'tests/Cli/data/scan/Patterns.php'], 'region' => ['startLine' => 25]],
            $run['results'][0]['locations'][0]['physicalLocation'],
        );
        $this->assertCount(4, array_unique(array_map(static fn (array $result): string => $result['partialFingerprints']['regularExpression/v1'], $run['results'])));
    }

    #[Test]
    public function writesCodeQualityOfGitLab(): void
    {
        /** @var list<array{location: array<mixed>, severity: string, fingerprint: string}> $found */
        $found = json_decode(self::format('gitlab'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['minor', 'major', 'major', 'minor'], array_column($found, 'severity'));
        $this->assertSame(['path' => 'tests/Cli/data/scan/Patterns.php', 'lines' => ['begin' => 26]], ($found[1] ?? [])['location'] ?? null);
        $this->assertCount(4, array_unique(array_column($found, 'fingerprint')));
    }

    #[Test]
    public function writesCheckstyleAndJUnit(): void
    {
        $checkstyle = simplexml_load_string(self::format('checkstyle'));
        $this->assertNotFalse($checkstyle);
        $this->assertSame(['25', '26', '27', '30'], array_map(strval(...), self::nodes($checkstyle->xpath('file[@name="tests/Cli/data/scan/Patterns.php"]/error/@line'))));
        $this->assertCount(2, self::nodes($checkstyle->xpath('file/error[@severity="error" and @source="regex.invalid"]')));

        $junit = simplexml_load_string(self::format('junit'));
        $this->assertNotFalse($junit);
        $this->assertSame('4', (string) $junit['failures']);
        $this->assertCount(4, self::nodes($junit->xpath('testsuite/testcase/failure')));
        $this->assertStringContainsString('failures="0"', self::execute([self::DIRECTORY . '/sub', '--format=junit'])[1]);
    }

    #[Test]
    public function escapesWhatXmlCannotHold(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'regex') . '.php';
        file_put_contents($file, "<?php preg_match('/(\x01<&\"/', \$x);");

        try {
            foreach (['checkstyle', 'junit'] as $format) {
                $xml = simplexml_load_string(self::execute([$file, '--format=' . $format])[1]);
                $this->assertNotFalse($xml);
                $this->assertStringContainsString('/(\\x01<&"/: Invalid', implode('', array_map(strval(...), self::nodes($xml->xpath('//@message')))));
            }
        } finally {
            unlink($file);
        }
    }

    #[Test]
    public function doesNotFailOnNotes(): void
    {
        [$exit, $output] = self::execute([self::DIRECTORY . '/Patterns.php', '--all', '--no-redos', '--format=github', '--call=x']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('::notice', $output);

        $file = tempnam(sys_get_temp_dir(), 'regex') . '.php';
        file_put_contents($file, '<?php preg_match("/[0-9]/", $x);');
        [$exit, $output] = self::execute([$file, '--all', '--format=github']);
        unlink($file);
        $this->assertSame(0, $exit);
        $this->assertStringStartsWith('::notice', $output);
    }

    #[Test]
    public function keepsWhatIsKnownInABaseline(): void
    {
        $baseline = (string) tempnam(sys_get_temp_dir(), 'regex');
        $file = $baseline . '.php';
        $code = "<?php\npreg_match('/(/', \$x);\npreg_match('/^(a+)+\$/', \$x);\n";

        try {
            file_put_contents($file, $code);
            $this->assertSame([0, "2 findings kept in {$baseline}\n", ''], self::execute([$file, '--write-baseline=' . $baseline]));

            // the lines move; a second one of a kind known once is new
            file_put_contents($file, "<?php\n\n\n" . substr($code, 6) . "preg_match('/(/', \$x);\n");
            [$exit, $output] = self::execute([$file, '--baseline=' . $baseline]);
            $this->assertSame(1, $exit);
            $this->assertStringStartsWith($file . ':6: /(/', $output);
            $this->assertSame(1, substr_count($output, "\n"));
        } finally {
            unlink($file);
            unlink($baseline);
        }

        $this->assertSame(2, self::execute([self::DIRECTORY, '--baseline=/no/such.json'])[0]);
        $this->assertSame(2, self::execute([self::DIRECTORY, '--baseline=' . __FILE__])[0]);
        $this->assertSame(2, self::execute([self::DIRECTORY, '--format=xml'])[0]);
    }
}
