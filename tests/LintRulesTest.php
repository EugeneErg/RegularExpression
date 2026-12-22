<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Cli\Application;
use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;
use function array_merge;
use function array_unique;
use function fopen;
use function rewind;
use function sort;
use function stream_get_contents;

/**
 * The linter as a set of rules: a rule of one's own, rules left out.
 *
 * @internal
 */
final class LintRulesTest extends TestCase
{
    /**
     * @param list<Finding> $findings
     *
     * @return list<string>
     */
    private static function codes(array $findings): array
    {
        return array_map(static fn (Finding $finding): string => $finding->rule, $findings);
    }

    #[Test]
    public function theRulesOfTheLibraryReportTheirCodes(): void
    {
        $codes = array_unique(array_merge(...array_map(static fn ($rule): array => $rule->codes(), Linter::rules())));
        sort($codes);

        $this->assertCount(50, $codes);
        $this->assertContains('class.suspiciousRange', $codes);
        $this->assertContains('redos', $codes);
    }

    #[Test]
    public function takesARuleOfOnesOwn(): void
    {
        $noX = new class() implements NodeRule {
            public function codes(): array
            {
                return ['custom.noX'];
            }

            public function checkNode(SyntaxNode $node, Check $check): void
            {
                if ($node instanceof Literal && (string) $node === 'x' && !$check->context->has('i')) {
                    $check->report('custom.noX', Finding::WARNING, 'x is not allowed', (string) $node, 'y');
                }
            }
        };
        $modifiers = new class() implements PatternRule {
            public function codes(): array
            {
                return ['custom.modifiers'];
            }

            public function checkPattern(Check $check): void
            {
                $check->report('custom.modifiers', Finding::INFO, 'modifiers ' . $check->scope->regex->modifiers, '');
            }
        };
        $linter = new Linter($noX, $modifiers);

        $findings = $linter->lint(RegularExpression::fromPattern('/ax(?i:x)/m'));

        $this->assertSame(['custom.noX', 'custom.modifiers'], self::codes($findings));
        $this->assertSame('x', $findings[0]->part);
        $this->assertSame('modifiers m', $findings[1]->message);
        $this->assertSame(['class.single', 'custom.noX', 'custom.modifiers'], self::codes(Linter::default()->with($noX, $modifiers)->lint(RegularExpression::fromPattern('/[a]x/'), 0)));
    }

    #[Test]
    public function leavesCodesOut(): void
    {
        $regex = RegularExpression::fromPattern('/[a][A-z]/');

        $this->assertSame(['class.single', 'class.suspiciousRange'], self::codes(Linter::default()->lint($regex, 0)));
        $this->assertSame(['class.suspiciousRange'], self::codes(Linter::default()->without('class.single')->lint($regex, 0)));
        $this->assertSame([], self::codes(Linter::default()->without('class.single', 'class.suspiciousRange')->lint($regex, 0)));
        $this->assertSame([], self::codes((new Linter())->lint($regex, 0)), 'a linter without rules finds nothing');
    }

    #[Test]
    public function leavesCodesOutFromTheCommandLine(): void
    {
        $output = fopen('php://memory', 'w+');
        $errors = fopen('php://memory', 'w+');
        $this->assertIsResource($output);
        $this->assertIsResource($errors);

        $exit = (new Application($output, $errors))->run(['lint', '/[A-z]/', '--without=class.suspiciousRange, class.single', '--all']);
        rewind($output);

        $this->assertSame(0, $exit);
        $this->assertSame("nothing found\n", stream_get_contents($output));
    }
}
