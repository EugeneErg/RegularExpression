<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\RegularExpression;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class PhpRangeTest extends TestCase
{
    #[Test]
    #[DataProvider('provideReadsConstraintsCases')]
    public function readsConstraints(string $constraint, string $versions): void
    {
        $this->assertSame($versions, implode(' ', PhpRange::of($constraint)->versions));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideReadsConstraintsCases(): iterable
    {
        yield 'from' => ['>=8.3', '8.3 8.4 8.5'];

        yield 'from a release' => ['>=8.3.10', '8.3 8.4 8.5'];

        yield 'caret' => ['^8.4', '8.4 8.5'];

        yield 'caret of a major' => ['^7.4', '7.4'];

        yield 'tilde' => ['~8.3', '8.3 8.4 8.5'];

        yield 'tilde of a release' => ['~8.3.0', '8.3'];

        yield 'either' => ['~8.1.0 || 8.3.*', '8.1 8.3'];

        yield 'one bar' => ['^7.4|^8.4', '7.4 8.4 8.5'];

        yield 'both' => ['>=8.1 <8.3', '8.1 8.2'];

        yield 'with commas and spaces' => ['>= 8.1, < 8.3', '8.1 8.2'];

        yield 'a hyphen' => ['8.1 - 8.3', '8.1 8.2 8.3'];

        yield 'one' => ['8.2', '8.2'];

        yield 'all but one' => ['>=8.2 !=8.3.*', '8.2 8.4 8.5'];

        yield 'all but a release' => ['>=8.3 !=8.4.1', '8.3 8.4 8.5'];

        yield 'below' => ['<8.0', '7.3 7.4'];
    }

    #[Test]
    #[DataProvider('provideRefusesWhatIsNoConstraintCases')]
    public function refusesWhatIsNoConstraint(string $constraint): void
    {
        $this->expectException(InvalidArgumentException::class);
        PhpRange::of($constraint);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRefusesWhatIsNoConstraintCases(): iterable
    {
        yield 'a word' => ['abc'];

        yield 'nothing' => [''];

        yield 'half of one' => ['^8.1 || '];

        yield 'no version there is' => ['>=9.0'];
    }

    /**
     * @param list<string> $expected
     */
    #[Test]
    #[DataProvider('provideTellsWhatSomeVersionsRefuseCases')]
    public function tellsWhatSomeVersionsRefuse(string $pattern, string $php, array $expected): void
    {
        $found = array_filter(
            Linter::default()->forPhp(PhpRange::of($php))->lint(RegularExpression::fromPattern($pattern), 0),
            static fn (Finding $finding): bool => preg_match('{^(?:php|pcre)\\.}', $finding->rule) === 1,
        );

        $this->assertSame($expected, array_map(static fn (Finding $finding): string => $finding->severity . ' ' . $finding->rule, array_values($found)));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function provideTellsWhatSomeVersionsRefuseCases(): iterable
    {
        yield 'nothing' => ['/^a+$/D', '>=7.3', []];

        yield 'a script' => ['/\\p{Vithkuqi}/u', '>=8.0', ['error php.refused']];

        yield 'a script all have' => ['/\\p{Vithkuqi}/u', '>=8.1', []];

        yield 'a modifier' => ['/(a)/n', '^8.1', ['error php.refused']];

        yield 'a modifier all have' => ['/(a)/n', '^8.2', []];

        yield 'an assertion by name' => ['/(*pla:a)/', '>=7.3', ['error php.refused']];

        yield 'a NUL' => ["/a\0/", '^8.1', ['error php.refused']];

        yield 'words of Unicode' => ['/\\w+/u', '^8.3', ['info php.meaningChanges']];

        yield 'words of ASCII' => ['/\\w+/', '^8.3', []];

        yield 'words where nothing changes' => ['/\\w+/u', '^8.4', []];

        yield 'braces that change' => ['/a{,3}/', '^8.3', ['warning pcre.meaningChanges']];

        yield 'braces where nothing changes' => ['/a{,3}/', '^8.4', []];
    }

    #[Test]
    public function namesTheVersions(): void
    {
        $this->assertSame(['8.1', '8.1 and 8.2', '8.1 to 8.3'], [
            PhpRange::words(['8.1']), PhpRange::words(['8.1', '8.2']), PhpRange::words(['8.1', '8.2', '8.3']),
        ]);
    }
}
