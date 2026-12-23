<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Cli\Application;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use const JSON_THROW_ON_ERROR;

/**
 * The patterns found in the code: each is broken, /(1/, to be named in what is reported.
 *
 * @internal
 */
final class PatternCallsTest extends TestCase
{
    private const HEAD = <<<'PHP'
        <?php
        namespace App;
        use Assert\Assert as Lazy;
        use Assert\Assertion;
        use Composer\Pcre\Preg;
        use Composer\Pcre\Regex as ComposerRegex;
        use Illuminate\Support\Str;
        use Nette\Utils\Strings;
        use Respect\Validation\Validator as v;
        use Spatie\Regex\Regex;
        use Symfony\Component\Finder\Finder;
        use Webmozart\Assert\Assert;
        use function Symfony\Component\String\b;
        use function Symfony\Component\String\u;

        PHP;

    /**
     * @return list<array{line: int, kind: string, message: string}>
     */
    private static function scan(string ...$files): array
    {
        $directory = sys_get_temp_dir() . '/' . uniqid('regex-calls-', true);
        mkdir($directory);

        foreach ($files as $index => $code) {
            file_put_contents("{$directory}/{$index}.php", $code);
        }

        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        self::assertIsResource($output);
        self::assertIsResource($errors);

        try {
            (new Application($output, $errors))->run(['scan', $directory, '--json', '--unread', '--call=App\\my_match#1,\\App\\Text::check,App\\Text::own#0']);
        } finally {
            foreach (array_keys($files) as $index) {
                unlink("{$directory}/{$index}.php");
            }

            rmdir($directory);
        }

        rewind($output);

        /** @var list<array{line: int, kind: string, message: string}> */
        return json_decode((string) stream_get_contents($output), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string> the patterns reported
     */
    private static function found(string $code): array
    {
        $found = [];

        foreach (self::scan(self::HEAD . $code) as ['message' => $message, 'kind' => $kind]) {
            if ($kind === 'invalid' || $kind === 'redos') {
                $found[] = (string) preg_replace('{: Invalid regular expression: .*+| can backtrack .*+}s', '', $message);
            }
        }

        return $found;
    }

    #[Test]
    #[DataProvider('provideFindsTheCallsGivenAPatternCases')]
    #[DataProvider('provideReadsWhatThePatternIsKeptInCases')]
    #[DataProvider('provideLeavesOutWhatIsIgnoredCases')]
    public function finds(string $code, string $patterns): void
    {
        $this->assertSame($patterns, implode(' ', self::found($code)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFindsTheCallsGivenAPatternCases(): iterable
    {
        yield 'preg_match()' => ['preg_match("/(1/", $x);', '/(1/'];

        yield 'preg_replace_callback_array()' => ['preg_replace_callback_array(["/(1/" => $f, "/(2/" => $f], $x);', '/(1/ /(2/'];

        yield 'an array, some of it known' => ['preg_replace(["/(1/", $y, "/(2/"], "", $x);', '/(1/ /(2/'];

        yield 'a function of Safe' => ['\\Safe\\preg_match("/(1/", $x);', '/(1/'];

        yield 'filter_var()' => ['filter_var($x, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => "/(1/"]]);', '/(1/'];

        yield 'filter_var() with another filter' => ['filter_var($x, FILTER_VALIDATE_INT, ["options" => ["regexp" => "/(1/"]]);', ''];

        yield 'RegexIterator' => ['new \\RegexIterator($x, "/(1/");', '/(1/'];

        yield 'composer/pcre' => ['Preg::isMatch("/(1/", $x); ComposerRegex::replace("/(2/", "", $x); Preg::replaceCallbackArray(["/(3/" => $f], $x);', '/(1/ /(2/ /(3/'];

        yield 'a class of the same name' => ['Other\\Preg::isMatch("/(1/", $x);', ''];

        yield 'nette/utils' => ['Strings::match($x, "/(1/"); Strings::replace($x, ["/(2/" => "", "/(3/" => ""]); Strings::replace($x, ["/(4/"], "");', '/(1/ /(2/ /(3/ /(4/'];

        yield 'nette/utils with utf8' => ['Strings::match($x, "/(1/", utf8: true); Strings::replace($x, "/(2/", "", -1, false, false, true);', '/(1/u /(2/u'];

        yield 'spatie/regex' => ['Regex::match("/(1/", $x); Regex::replace("/(2/", "", $x);', '/(1/ /(2/'];

        yield 'Laravel Str' => ['Str::isMatch(["/(1/", "/(2/"], $x); Str::of($x)->trim()->replaceMatches("/(3/", ""); str($x)->test("/(4/");', '/(1/ /(2/ /(3/ /(4/'];

        yield 'Laravel split() by a length' => ['Str::of($x)->split(3); Str::of($x)->split("3");', ''];

        yield 'Symfony strings' => ['u($x)->lower()->match("/(1/"); b($x)->replaceMatches("/(2/", "");', '/(1/u /(2/'];

        yield 'Finder' => ['(new Finder())->in("x")->name("/^(a+)+$/")->name("*.php")->notName("/(/");', '/^(a+)+$/'];

        yield 'webmozart/assert' => ['Assert::regex($x, "/(1/"); Assert::allNullOrNotRegex($x, "/(2/");', '/(1/ /(2/'];

        yield 'beberlei/assert' => ['Assertion::regex($x, "/(1/"); Lazy::that($x)->string()->regex("/(2/"); Lazy::lazy()->that($x)->regex("/(3/");', '/(1/ /(2/ /(3/'];

        yield 'Respect' => ['v::regex("/(1/"); v::stringType()->regex("/(2/");', '/(1/ /(2/'];

        yield 'PHPUnit' => ['class T { function t() { $this->assertMatchesRegularExpression("/(1/", $x); self::assertDoesNotMatchRegularExpression("/(2/", $x); $this->expectExceptionMessageMatches("/(3/"); } }', '/(1/ /(2/ /(3/'];

        yield 'Pest' => ['expect($x)->not->toMatch("/(1/"); $x->toMatch("/(2/");', '/(1/'];

        yield 'an argument by its name' => ['Preg::match(subject: $x, pattern: "/(1/");', '/(1/'];

        yield 'a callable' => ['array_map(Preg::match(...), $x); array_map(preg_quote(...), $x);', ''];

        yield 'its own' => ['my_match($x, "/(1/"); Text::check("/(2/"); class Text { function f() { $this->own("/(3/"); } } other("/(4/");', '/(1/ /(2/ /(3/'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideReadsWhatThePatternIsKeptInCases(): iterable
    {
        yield 'a constant of the class' => ['class A { const RE = "/(1/"; function f() { preg_match(self::RE, $x); } }', '/(1/'];

        yield 'a constant made of others' => ['class A extends B { const RE = "/" . self::C . parent::D . "/"; const C = "(1"; } class B { const D = "2"; } preg_match(A::RE, $x);', '/(12/'];

        yield 'a constant inherited' => ['interface I { const RE = "/(1/"; } class A implements I {} class B extends A {} preg_match(B::RE, $x);', '/(1/'];

        yield 'a constant outside classes' => ['const RE = "/(1/"; preg_match(RE, $x);', '/(1/'];

        yield 'a place in an array' => ['class A { const RE = ["a" => "/(1/", "b" => "/(2/"]; } preg_match(A::RE["b"], $x);', '/(2/'];

        yield 'a private property never written' => ['class A { private $re = "/(1/"; private static $s = "/(2/"; function f() { preg_match($this->re, $x); preg_match(self::$s, $x); } }', '/(1/ /(2/'];

        yield 'a property written' => ['class A { private $re = "/(1/"; function f() { preg_match($this->re, $x); } function g() { $this->re = $y; } }', ''];

        yield 'a property others can write' => ['class A { protected $re = "/(1/"; function f() { preg_match($this->re, $x); } }', ''];

        yield 'a variable' => ['$re = "/(1/"; preg_match($re, $x);', '/(1/'];

        yield 'a variable of another function' => ['function f() { $re = "/(1/"; } function g() { preg_match($re, $x); }', ''];

        yield 'a variable written twice' => ['$re = "/(1/"; if ($x) { $re = "/(2/"; } preg_match($re, $x);', ''];

        yield 'a variable added to' => ['$re = "/(1/"; $re .= "i"; preg_match($re, $x);', ''];

        yield 'a parameter' => ['function f($re = "/(1/") { preg_match($re, $x); }', ''];

        yield 'a variable written by a function' => ['$re = "/(1/"; preg_match("/a/", $x, $re); preg_match($re, $x);', ''];

        yield 'a variable written by extract()' => ['$re = "/(1/"; extract($x); preg_match($re, $x);', ''];

        yield 'a variable of itself' => ['$re = $re . "a"; preg_match($re, $x); $a = $b . $b; $b = $a . $a; preg_match($a, $x);', ''];

        yield 'a variable an arrow function reads' => ['$re = "/(1/"; fn ($x) => preg_match($re, $x);', '/(1/'];

        yield 'a parameter of an arrow function' => ['$re = "/(1/"; fn ($re) => preg_match($re, $x);', ''];

        yield 'a variable a closure uses' => ['$re = "/(1/"; $no = "/(2/"; function () use ($re) { preg_match($re, $x); preg_match($no, $x); };', '/(1/'];

        yield 'the values of an array' => ['foreach (["/(1/", "/(2/"] as $re) { preg_match($re, $x); }', '/(1/ /(2/'];

        yield 'its keys' => ['class A { const MAP = ["/(1/" => 1, "/(2/" => [2]]; } foreach (A::MAP as $re => $y) { preg_match($re, $x); }', '/(1/ /(2/'];

        yield 'a choice' => ['preg_match($x ? "/(1/" : "/(2/", $x); preg_match(match ($x) { 1 => "/(3/", default => throw new \\Exception() }, $x);', '/(1/ /(2/ /(3/'];

        yield 'a string put together' => ['$a = "(1"; preg_match("/$a/", $x); preg_match(sprintf("/%s%s/", $a, "b"), $x); preg_match("/" . implode("|", ["a", "(2"]) . "/", $x); preg_match("/" . preg_quote("(") . "(3/", $x);', '/(1/ /(1b/ /a|(2/ /\\((3/'];

        yield 'one put together of what is not known' => ['preg_match("/($a/", $x); preg_match(sprintf("/(%d/", 1), $x); preg_match("/" . implode("|", ["(", $y]) . "/", $x);', ''];

        yield 'an assignment' => ['preg_match($re = "/(1/", $x);', '/(1/'];
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideLeavesOutWhatIsIgnoredCases(): iterable
    {
        yield 'on the line' => ['preg_match("/(1/", $x); // @regex-ignore', ''];

        yield 'on the line above' => ["/* @regex-ignore invalid: as it should be */\npreg_match('/(1/', \$x);\npreg_match('/(2/', \$x);", '/(2/'];

        yield 'another code' => ['preg_match("/(1/", $x); // @regex-ignore redos, class.single', '/(1/'];

        yield 'in a string' => ['preg_match("/(1/", "// @regex-ignore");', '/(1/'];
    }

    #[Test]
    #[DataProvider('provideFindsPregQuoteWithoutTheDelimiterCases')]
    public function findsPregQuoteWithoutTheDelimiter(string $code, string|null $delimiter): void
    {
        $found = [];

        foreach (self::scan(self::HEAD . $code) as ['message' => $message, 'kind' => $kind]) {
            if ($kind === 'quote.delimiter') {
                $found[] = $message;
            }
        }

        $this->assertCount($delimiter === null ? 0 : 1, $found);

        if ($delimiter !== null) {
            $this->assertStringContainsString("Write preg_quote(…, '{$delimiter}').", $found[0]);
        }
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function provideFindsPregQuoteWithoutTheDelimiterCases(): iterable
    {
        yield 'without it' => ['preg_match("/^" . preg_quote($a) . "$/", $x);', '/'];

        yield 'with it' => ['preg_match("/^" . preg_quote($a, "/") . "$/", $x);', null];

        yield 'one it escapes' => ['preg_match("{^" . preg_quote($a) . "$}", $x); preg_match("#^" . preg_quote($a) . "$#", $x);', null];

        yield 'a value that has none' => ['preg_match("/" . preg_quote("a.b") . $y . "/", $x);', null];

        yield 'each of a list' => ['Preg::match("~" . implode("|", array_map("preg_quote", $a)) . "~", $x);', '~'];

        yield 'in an arrow function' => ['preg_match("@" . implode("|", array_map(fn ($s) => preg_quote($s), $a)) . "@", $x);', '@'];

        yield 'a delimiter not known' => ['preg_match($d . preg_quote($a) . $d, $x);', null];
    }

    #[Test]
    #[DataProvider('provideReadsWhatIsAroundAQuotedTextCases')]
    public function readsWhatIsAroundAQuotedText(string $code, string $messages): void
    {
        $this->assertSame($messages, implode(' ; ', array_map(
            static fn (array $found): string => explode(': ', $found['message'])[0] . ' ' . $found['kind'],
            self::scan(self::HEAD . $code),
        )));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideReadsWhatIsAroundAQuotedTextCases(): iterable
    {
        yield 'a mistake after it' => ['preg_match("/^" . preg_quote($a, "/") . "[A-z]/", $x);', '/^…[A-z]/ class.suspiciousRange'];

        yield 'one kept in a variable' => ['$t = preg_quote($a, "~"); preg_match("~<$t>(1</$t>~", $x);', '~<…>(1</…>~ invalid'];

        yield 'a list of them' => ['preg_match("/(?:" . implode("|", array_map(fn ($s) => preg_quote($s, "/"), $a)) . ")[A-z]/", $x);', '/(?:…|…)[A-z]/ class.suspiciousRange'];

        yield 'two of them' => ['preg_match(sprintf("{%s:%s(ab|ab)}", preg_quote($a), preg_quote($b)), $x);', '{…:…(ab|ab)} alternation.duplicate'];

        yield 'what depends on it' => ['preg_match("/^(?!" . preg_quote($a, "/") . ")\\\\w+/", $x);', ''];

        yield 'nothing wrong' => ['preg_match("/\\\\b" . preg_quote($a, "/") . "\\\\b/i", $x);', ''];

        yield 'a text not quoted beside it' => ['preg_match("/" . $b . preg_quote($a, "/") . "[A-z]/", $x);', 'the pattern given to preg_match() is known only at run time unread'];

        yield 'a delimiter it could hold' => ['preg_match("@" . preg_quote($a, "@") . "[A-z]@", $x);', 'the pattern given to preg_match() is known only at run time unread'];
    }

    #[Test]
    #[DataProvider('provideFindsTestsThatAreNoneCases')]
    public function findsTestsThatAreNone(string $code, string $kinds): void
    {
        $this->assertSame($kinds, implode(' ', array_column(self::scan(self::HEAD . $code), 'kind')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideFindsTestsThatAreNoneCases(): iterable
    {
        yield 'digits, or none' => ['preg_match("/[0-9]*/", $x);', 'test.always'];

        yield 'with the match taken' => ['preg_match("/[0-9]*/", $x, $match);', ''];

        yield 'anchored at one end' => ['preg_match("/^\\\\s*(#.*)?/", $x);', 'test.always'];

        yield 'anchored at both' => ['preg_match("/^\\\\d*$/", $x);', ''];

        yield 'in x mode, with a comment' => ['Preg::isMatch("/a? # b/x", $x);', 'test.always'];

        yield 'an assertion' => ['class T { function t() { $this->assertMatchesRegularExpression("/a?/", $x, "no"); } }', 'test.always'];

        yield 'whether a text is UTF-8' => ['preg_match("//u", $x);', ''];

        yield 'the same, anchored' => ['preg_match("{^.*+$}Dsu", $x); preg_match("/.*/u", $x);', ''];

        yield 'words of UTF-8, or none' => ['preg_match("/\\\\w*/u", $x);', 'test.always'];

        yield 'words bound at one end' => ['preg_match("/^admin|root$/", $x);', 'anchor.alternation'];

        yield 'marks at the ends' => ['preg_match("/^\\\\s+|\\\\s+$/", $x); preg_match("/^a|a$/", $x);', ''];
    }

    #[Test]
    public function readsConstantsOfOtherFiles(): void
    {
        $found = self::scan('<?php preg_match(\\A\\Patterns::RE, $x);', '<?php const', '<?php namespace A; class Patterns { const RE = "/(1/"; }');

        $this->assertSame(['/(1/: Invalid regular expression: Compilation failed: missing closing parenthesis at offset 2.'], array_column($found, 'message'));
    }

    #[Test]
    public function saysWhatIsKnownOnlyAtRunTime(): void
    {
        $this->assertSame(['the pattern given to Preg::match() is known only at run time'], array_column(self::scan('<?php Composer\\Pcre\\Preg::match($y, $x);'), 'message'));
    }

    #[Test]
    public function refusesACallThatIsNone(): void
    {
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($errors);

        $this->assertSame(2, (new Application($errors, $errors))->run(['scan', __FILE__, '--call=App\\Text->check']));
    }

    #[Test]
    public function showsAPatternOnOneLine(): void
    {
        $this->assertSame(['/a ( b/x'], self::found("preg_match('/a\n\t ( b/x', \$x);"));
        $this->assertSame(['/(\\xE9/'], self::found("preg_match('/(\xE9/', \$x);"));
        $this->assertSame(['/(' . str_repeat('é', 98) . '…' . str_repeat('é', 13) . '/u'], self::found("preg_match('/(" . str_repeat('é', 200) . "/u', \$x);"));
    }
}
