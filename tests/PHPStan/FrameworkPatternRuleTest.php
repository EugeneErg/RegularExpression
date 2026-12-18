<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use EugeneErg\RegularExpression\PHPStan\FrameworkPatternRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<FrameworkPatternRule>
 *
 * @internal
 */
final class FrameworkPatternRuleTest extends RuleTestCase
{
    private bool $enabled = true;

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon', __DIR__ . '/frameworks.neon'];
    }

    #[Test]
    public function checksThePatternsOfFrameworks(): void
    {
        $this->analyse([__DIR__ . '/data/frameworks.php'], [
            ['Laravel route where() for {code} [A-z]+: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 18],
            ['Laravel route where() for {page} (\\d+: invalid regular expression: Compilation failed: missing closing parenthesis.', 19],
            ['Laravel Route::pattern() for {id} ^(a+)+$: can backtrack without end (exponential ReDoS): it repeats a part that repeats itself: a run of text can be split between the two in very many ways; PCRE gives up on "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!", at (a+)+. Write (a+)++ instead.', 20],
            ['Laravel validation rule regex /^[jpg: Laravel splits the rules of a field at every |; if the pattern has one, write the rules as an array.', 23],
            ['Laravel validation rule regex /^(a: Laravel splits the rules of a field at every |; if the pattern has one, write the rules as an array.', 25],
            ['Symfony Regex constraint /^[A-z]+$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 31],
            ['Symfony Regex constraint /^(/: invalid regular expression: Compilation failed: missing closing parenthesis at offset 2.', 33],
            ['Symfony route requirement for {x} a\\bb: \\b between a and b is never true: this never matches, at \\b.', 38],
            ['Symfony Regex constraint /\\p{L}+/: a Unicode property without the u modifier reads bytes: é is two bytes, and neither is a letter, at \\p{L}.', 45],
            ['Assert regex rule /^[A-z]+$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 50],
            ['Assert regex rule ~(~u: invalid regular expression: Compilation failed: missing closing parenthesis at offset 1.', 51],
            ['Assert regex rule /^(a+)+$/: can backtrack without end (exponential ReDoS): it repeats a part that repeats itself: a run of text can be split between the two in very many ways; PCRE gives up on "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!", at (a+)+. Write (a+)++ instead.', 52],
            ['Assert regex rule /^[A-z]$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 56],
            ['Assert Regex attribute /(/: invalid regular expression: Compilation failed: missing closing parenthesis at offset 1.', 62],
            ['Assert Regex attribute /^[A-z]+$/u: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 68],
        ]);
    }

    #[Test]
    public function canBeSwitchedOff(): void
    {
        $this->enabled = false;

        $this->analyse([__DIR__ . '/data/frameworks.php'], []);
    }

    protected function getRule(): Rule
    {
        return new FrameworkPatternRule($this->enabled, reDoSSeconds: 0.5);
    }
}
