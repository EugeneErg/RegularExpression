<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use EugeneErg\RegularExpression\PHPStan\UnknownGroupRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<UnknownGroupRule>
 *
 * @internal
 */
final class UnknownGroupRuleTest extends RuleTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon'];
    }

    #[Test]
    public function reportsUnknownGroups(): void
    {
        $this->analyse([__DIR__ . '/data/rules.php'], [
            ['/(?<year>\\d{4})-(\\d\\d)/ has no group "yaer"; its groups are 0, 1 "year", 2.', 18],
            ['/(?<year>\\d{4})-(\\d\\d)/ has no group 3; its groups are 0, 1 "year", 2.', 19],
            ['/(?<year>\\d{4})-(\\d\\d)/ has no group "month"; its groups are 0, 1 "year", 2.', 21],
        ]);
    }

    protected function getRule(): Rule
    {
        return new UnknownGroupRule();
    }
}
