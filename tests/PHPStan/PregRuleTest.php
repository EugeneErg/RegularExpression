<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use EugeneErg\RegularExpression\PHPStan\PregRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<PregRule>
 *
 * @internal
 */
final class PregRuleTest extends RuleTestCase
{
    private bool $enabled = true;

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon'];
    }

    #[Test]
    public function checksThePatternsOfPregCalls(): void
    {
        $this->analyse([__DIR__ . '/data/preg.php'], [
            ['/^[A-z]+$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 10],
            ['/^[A-z]+$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 11],
            ['/a$b/: $ is the end of a line, but b comes after it here: this never matches, at $.', 12],
            ['/^(a+)+$/ can backtrack without end (exponential ReDoS) at (a+)+: it repeats a part that repeats itself: a run of text can be split between the two in very many ways. An input of 33 characters exhausts the backtrack limit: "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa!". Write (a+)++: it avoids that and matches the same.', 13],
            ['$2 in the replacement for /(y)/ is a group the pattern does not have: it is replaced by nothing.', 14],
            ['$10 in the replacement for /(\\w+)/ is a group the pattern does not have: it is replaced by nothing. For group 1 and the digit 0 write ${1}0.', 16],
            ['${year} in the replacement for /(?<year>\\d+)/ is put in as it is written: a replacement takes groups by number only, write ${1}.', 17],
            ['/[jpg|png]/: | in a class is a character like any other: the class matches one character, not one of the words, at [jpg|png]. Write (?:jpg|png) instead.', 19],
            ['/^(?=.*\\d)[a-z]+$/D: no string matches this pattern: its parts contradict each other, at ^(?=.*\\d)[a-z]+$.', 23],
            ['/(/: Invalid regular expression: Compilation failed: missing closing parenthesis at offset 1.', 24],
            ['/[A-z]/: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 25],
            ['/(/: Invalid regular expression: Compilation failed: missing closing parenthesis at offset 1.', 26],
            ['preg_quote() without the delimiter leaves / as it is, and the pattern given to preg_match() is delimited by it: a value with / breaks the pattern. Write preg_quote(…, \'/\').', 27],
        ]);
    }

    #[Test]
    public function canBeSwitchedOff(): void
    {
        $this->enabled = false;

        $this->analyse([__DIR__ . '/data/preg.php'], []);
    }

    protected function getRule(): Rule
    {
        return new PregRule($this->enabled, reDoSSeconds: 0.5, calls: ['matches#1']);
    }
}
