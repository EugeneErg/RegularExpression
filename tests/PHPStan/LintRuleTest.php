<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use EugeneErg\RegularExpression\PHPStan\LintRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<LintRule>
 *
 * @internal
 */
final class LintRuleTest extends RuleTestCase
{
    private bool $enabled = true;

    private bool $simplifications = false;

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon'];
    }

    #[Test]
    public function reportsLikelyMistakes(): void
    {
        $this->analyse([__DIR__ . '/data/lint.php'], [
            ['/^[A-z]+$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 11],
        ]);
    }

    #[Test]
    public function reportsSimplificationsWhenAsked(): void
    {
        $this->simplifications = true;

        $this->analyse([__DIR__ . '/data/lint.php'], [
            ['/^[A-z]+$/D: the range A-z takes the punctuation between letters and digits too, at A-z. Write A-Za-z instead.', 11],
            ['/[0-9]+/: [0-9] is \\d without the u modifier, at [0-9]. Write \\d instead.', 12],
        ]);
    }

    #[Test]
    public function canBeSwitchedOff(): void
    {
        $this->enabled = false;

        $this->analyse([__DIR__ . '/data/lint.php'], []);
    }

    protected function getRule(): Rule
    {
        return new LintRule($this->enabled, $this->simplifications);
    }
}
