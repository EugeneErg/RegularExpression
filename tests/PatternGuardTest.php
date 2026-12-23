<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Guard\PatternGuard;
use EugeneErg\RegularExpression\Guard\Reason;
use EugeneErg\RegularExpression\Guard\RejectedPatternException;
use EugeneErg\RegularExpression\Laravel\ValidPattern as Rule;
use EugeneErg\RegularExpression\Symfony\ValidPattern;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\PotentiallyTranslatedString;
use Illuminate\Translation\Translator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Validation;

use function ini_get;

/**
 * @internal
 */
final class PatternGuardTest extends TestCase
{
    #[Test]
    #[DataProvider('provideJudgesCases')]
    public function judges(string $pattern, Reason|null $reason): void
    {
        $this->assertSame($reason, (new PatternGuard())->check($pattern)?->reason);
    }

    /**
     * @return iterable<string, array{string, Reason|null}>
     */
    public static function provideJudgesCases(): iterable
    {
        yield 'fine' => ['/^[a-z]+\\d{2,}$/i', null];

        yield 'lookarounds and names' => ['/(?<y>\\d{4})(?=-)/u', null];

        yield 'blank' => [' ', Reason::Blank];

        yield 'long' => ['/' . str_repeat('é', 499) . '/', Reason::TooLong];

        yield 'long enough' => ['/' . str_repeat('é', 498) . '/', null];

        yield 'not UTF-8' => ["/\xFF/", Reason::Encoding];

        yield 'not closed' => ['/(/', Reason::Invalid];

        yield 'no delimiters' => ['abc', Reason::Invalid];

        yield 'a modifier' => ['/a/A', Reason::Modifier];

        yield 'recursion' => ['/a(?R)?b/', Reason::Construct];

        yield 'a verb' => ['/a(*COMMIT)b/', Reason::Construct];

        yield 'a verb in a group' => ['/(?:a|(b(*SKIP)c))/', Reason::Construct];

        yield 'a callout' => ['/a(?C1)b/', Reason::Construct];

        yield 'a start option' => ['/(*LIMIT_MATCH=9)a/', Reason::Construct];

        yield 'a byte' => ['/a\\Cb/', Reason::Construct];

        yield 'the square of a long text' => ['/^(.+)\\[(.+)\\]$/', null];

        yield 'exponential' => ['/^(a+)+$/', Reason::ReDoS];
    }

    #[Test]
    public function givesThePatternToUse(): void
    {
        $jit = ini_get('pcre.jit');
        $this->assertSame('/(*NO_JIT)a.b/i', (string) (new PatternGuard())->accept('/a.b/i'));
        $this->assertSame($jit, ini_get('pcre.jit'));
        $this->assertSame('/a.b/i', (string) (new PatternGuard(jit: true))->accept('/a.b/i'));
        $this->assertTrue((new PatternGuard(delimited: false, modifiers: 'iu'))->accept('^É$')->matches('é'));
        $this->assertNull((new PatternGuard(advanced: true))->check('/a(?R)?b/'));
        $this->assertSame(Reason::ReDoS, (new PatternGuard(textLength: 5000))->check('/^(.+)\\[(.+)\\]$/')?->reason);
        $this->assertNull((new PatternGuard(reDoSSeconds: 0))->check('/^(a+)+$/'));
    }

    #[Test]
    public function saysWhy(): void
    {
        try {
            (new PatternGuard())->accept('/^(a+)+$/');
            self::fail('it is exponential');
        } catch (RejectedPatternException $exception) {
            $this->assertSame([Reason::ReDoS, '(a+)+'], [$exception->rejection->reason, $exception->rejection->part]);
            $this->assertSame('The pattern can take too long on some texts because of (a+)+; (a+)++ avoids it.', $exception->getMessage());
        }
    }

    #[Test]
    public function isAConstraintOfSymfony(): void
    {
        if (!class_exists(Validation::class)) {
            // symfony/validator is not installed
            $this->expectNotToPerformAssertions();

            return;
        }

        $validator = Validation::createValidator();
        $found = $validator->validate('(a+)+$', new ValidPattern(delimited: false));

        $this->assertCount(1, $found);
        $this->assertSame(ValidPattern::INVALID_PATTERN_ERROR, $found->get(0)->getCode());
        $this->assertStringContainsString('too long on some texts', (string) $found->get(0)->getMessage());
        $this->assertSame('No: invalid', (string) $validator->validate('/(/', new ValidPattern(message: 'No: {{ code }}'))->get(0)->getMessage());
        $this->assertCount(0, $validator->validate('/a/', new ValidPattern()));
        $this->assertCount(0, $validator->validate(null, new ValidPattern()));
        $this->assertCount(0, $validator->validate('', new ValidPattern()));
    }

    #[Test]
    public function isARuleOfLaravel(): void
    {
        if (!class_exists(Translator::class) || !interface_exists(ValidationRule::class)) {
            // illuminate/translation is not installed
            $this->expectNotToPerformAssertions();

            return;
        }

        $failed = [];
        $translator = new Translator(new ArrayLoader(), 'en');
        $fail = static function (string $message) use (&$failed, $translator): PotentiallyTranslatedString {
            $failed[] = $message;

            return new PotentiallyTranslatedString($message, $translator);
        };

        foreach (['/a/', '/(/', 5] as $value) {
            (new Rule())->validate('filter', $value, $fail);
        }

        (new Rule(translated: true))->validate('filter', '/(/', $fail);

        $this->assertSame(['The pattern is not valid: missing closing parenthesis at offset 1.', 'The :attribute field must be a string.', 'validation.pattern.invalid'], $failed);
    }
}
