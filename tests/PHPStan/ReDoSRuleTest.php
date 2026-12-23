<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use EugeneErg\RegularExpression\PHPStan\ReDoSRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<ReDoSRule>
 *
 * @internal
 */
final class ReDoSRuleTest extends RuleTestCase
{
    private bool $enabled = true;

    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon'];
    }

    #[Test]
    public function reportsReDoS(): void
    {
        $this->analyse([__DIR__ . '/data/rules.php'], [
            [
                '/^(\\w+\\s?)*$/ can backtrack without end (exponential ReDoS) at (\\w+\\s?)*: it repeats a part that repeats itself: '
                . 'a run of text can be split between the two in very many ways. An input of 33 characters exhausts the backtrack '
                . 'limit: "ssssssssssssssssssssssssssssssss!". Write (\\w+\\s?)*+: it avoids that and matches the same.',
                24,
            ],
        ]);
    }

    #[Test]
    public function canBeSwitchedOff(): void
    {
        $this->enabled = false;

        $this->analyse([__DIR__ . '/data/rules.php'], []);
    }

    protected function getRule(): Rule
    {
        return new ReDoSRule($this->enabled);
    }
}
