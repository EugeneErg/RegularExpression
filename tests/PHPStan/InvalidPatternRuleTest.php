<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use EugeneErg\RegularExpression\PHPStan\InvalidPatternRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use PHPUnit\Framework\Attributes\Test;

/**
 * @extends RuleTestCase<InvalidPatternRule>
 *
 * @internal
 */
final class InvalidPatternRuleTest extends RuleTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon'];
    }

    #[Test]
    public function reportsInvalidPatterns(): void
    {
        $this->analyse([__DIR__ . '/data/rules.php'], [
            ['Invalid regular expression: Compilation failed: missing closing parenthesis at offset 2.', 11],
            ['Invalid regular expression: Unknown modifier \'q\'.', 12],
            ['Invalid regular expression: Compilation failed: numbers out of order in {} quantifier at offset 5.', 13],
            ['Invalid regular expression: Unknown modifier \'Z\'.', 14],
        ]);
    }

    protected function getRule(): Rule
    {
        return new InvalidPatternRule();
    }
}
