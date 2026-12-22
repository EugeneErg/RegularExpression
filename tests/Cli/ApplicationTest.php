<?php

declare(strict_types=1);

namespace Tests\Cli;

use EugeneErg\RegularExpression\Cli\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function fopen;
use function fwrite;
use function rewind;
use function stream_get_contents;

/**
 * @internal
 */
final class ApplicationTest extends TestCase
{
    /**
     * @param list<string> $arguments
     *
     * @return array{int, string}
     */
    private static function execute(array $arguments, string $input = ''): array
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $stdin = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);
        self::assertIsResource($stdin);
        fwrite($stdin, $input);
        rewind($stdin);

        $exit = (new Application($output, $errors, $stdin))->run($arguments);
        rewind($output);

        return [$exit, (string) stream_get_contents($output)];
    }

    /**
     * @param list<string> $arguments
     */
    #[Test]
    #[DataProvider('provideRunsCases')]
    public function runs(array $arguments, int $code, string|null $output): void
    {
        [$exit, $written] = self::execute($arguments);

        $this->assertSame($code, $exit);

        if ($output !== null) {
            $this->assertSame($output, $written);
        }
    }

    /**
     * @return iterable<string, array{list<string>, int, string|null}>
     */
    public static function provideRunsCases(): iterable
    {
        yield 'compare: the same' => [['compare', '/a|b/', '/[ab]/'], 0, "the same for every string\n"];

        yield 'compare: one wider' => [
            ['compare', '/^\\d+$/', '/^\\d+$/D'], 1,
            "not the same: \"0\\n\"\nthe first finds a match wherever the second does, and in more strings\n",
        ];

        yield 'compare: another match' => [
            ['compare', '/.*a/s', '/a/'], 1,
            "not the same: \"ba\"\nboth find a match in the same strings, but not the same match\n",
        ];

        yield 'compare: nothing in common' => [['compare', '/^a$/D', '/^b$/D'], 1, "not the same: \"a\"\nno string has a match of both\n"];

        yield 'compare: groups aside' => [['compare', '--no-groups', '/(a)/', '/a/'], 0, "the same for every string\n"];

        yield 'compare: unknown' => [['compare', '/(a)\\1/', '/aa/'], 2, "unknown: it cannot be proven with \\g{1}\n"];

        yield 'compare: one pattern' => [['compare', '/a/'], 2, ''];

        yield 'diagram' => [['diagram', '/a/'], 0, null];

        yield 'transpile' => [['transpile', '/^\\d++$/D', '--to=go'], 0, "^\\d+\\z\n"];

        yield 'transpile: the code' => [['transpile', '/^\\d++$/D', '--to=python', '--code'], 0, "re.compile(r'^(?>[0-9]+)\\Z')\n"];

        yield 'transpile: what Go has not' => [['transpile', '/a(?=b)/', '--to=go'], 1, ''];

        yield 'transpile: no language' => [['transpile', '/a/'], 2, ''];

        yield 'format' => [['format', '/^a{2}b{2}c{2}$/', '--width=10'], 0, "/\n    ^a{2}\n    b{2}\n    c{2}$\n/x\n"];

        yield 'lint for versions of PHP' => [['lint', '/(a)/n', '--php=^8.1'], 1, "error php.refused at n: PHP 8.1 refuses it: the modifier n came with PHP 8.2\n"];

        yield 'lint for the versions of composer.json' => [['lint', '/(a)/n', '--php'], 0, "nothing found\n"];

        yield 'lint for no version' => [['lint', '/a/', '--php=abc'], 2, ''];

        yield 'scan for no version' => [['scan', 'src/Text', '--php=abc'], 2, ''];

        yield 'lint' => [['lint', '/[A-z]+/'], 1, "warning class.suspiciousRange at A-z: the range A-z takes the punctuation between letters and digits too — write A-Za-z\n"];

        yield 'lint, nothing' => [['lint', '/^\\d+$/D'], 0, "nothing found\n"];

        yield 'lint, notes' => [['lint', '/[0-9]/', '--all'], 0, "info class.digits at [0-9]: [0-9] is \\d without the u modifier — write \\d\n"];

        yield 'explain' => [['explain', '/\\d{4}/'], 0, "- a digit — 4 times\n"];

        yield 'optimize' => [['optimize', '/[0-9]+/'], 0, "/\\d+/\n- [0-9] becomes \\d\n"];

        yield 'generate' => [['generate', '/[a-c]{2}/', '--count=2', '--seed=3'], 0, null];

        yield 'redos' => [['redos', '/^\\d+$/', '--seconds=0.5'], 0, "none found\n"];

        yield 'pcre' => [['pcre', '/a/'], 0, "needs PCRE2 10.30\n"];

        yield 'an invalid pattern' => [['lint', '/(/'], 2, ''];

        yield 'no pattern' => [['lint'], 2, ''];

        yield 'help' => [[], 0, null];

        yield 'an unknown command' => [['nope', '/a/'], 2, ''];
    }

    #[Test]
    public function generatesFromTheInputAndReproducibly(): void
    {
        [$exit, $first] = self::execute(['generate', '-', '--count=3', '--seed=7'], "/[a-z]{3}\\d/\n");
        [, $second] = self::execute(['generate', '-', '--count=3', '--seed=7'], "/[a-z]{3}\\d/\n");

        $this->assertSame(0, $exit);
        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('{\\A(?:[a-z]{3}\\d\\n){3}\\z}', $first);
    }

    #[Test]
    public function writesFindingsAsJson(): void
    {
        [$exit, $written] = self::execute(['lint', '/[é]/', '--json']);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('"rule": "unicode.multibyteWithoutU"', $written);
        $this->assertStringContainsString('"severity": "error"', $written);
    }
}
