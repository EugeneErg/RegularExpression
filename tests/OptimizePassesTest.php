<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Optimize\NodePass;
use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\Optimize\Pass;
use EugeneErg\RegularExpression\Optimize\Step;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_map;

/**
 * The optimizer as a set of passes: a pass of one's own, passes left out.
 *
 * @internal
 */
final class OptimizePassesTest extends TestCase
{
    #[Test]
    public function thePassesOfTheLibraryHaveNames(): void
    {
        $this->assertSame(
            ['branches', 'characters', 'groups', 'quantifiers', 'lazy end', 'classes', 'digits', 'modifiers'],
            array_map(static fn (Pass $pass): string => $pass->name(), Optimizer::passes()),
        );
    }

    #[Test]
    public function leavesPassesOut(): void
    {
        $regex = RegularExpression::fromPattern('/(?:[0-9][0-9][0-9][0-9])-(?:a|b)/i');

        $this->assertSame('/\\d{4}-[ab]/i', (string) Optimizer::default()->optimize($regex)->optimized);
        $this->assertSame('/[0-9]{4}-[ab]/i', (string) Optimizer::default()->without('digits')->optimize($regex)->optimized);
        $this->assertSame('/\\d\\d\\d\\d-(?:a|b)/i', (string) Optimizer::default()->without('quantifiers', 'characters')->optimize($regex)->optimized);
        $this->assertFalse((new Optimizer())->optimize($regex)->changed(), 'an optimizer without passes changes nothing');
    }

    #[Test]
    public function takesAPassOfOnesOwn(): void
    {
        // \d as a class, for a team that writes digits so: the same without the u modifier
        $digits = new class() implements NodePass {
            public function name(): string
            {
                return 'digit class';
            }

            public function rewrite(SyntaxNode $node, Step $step): SyntaxNode
            {
                if ($node instanceof CharacterType && $node->type === 'd' && !$step->scope->utf) {
                    $step->change('\\d becomes [0-9]');

                    return new CharacterClass(false, new Range(new Literal(0x30), new Literal(0x39)));
                }

                return $node;
            }
        };

        $optimization = Optimizer::default()->without('digits')->with($digits)->optimize(RegularExpression::fromPattern('/a\\db/'));

        $this->assertSame('/a[0-9]b/', (string) $optimization->optimized);
        $this->assertSame(['\\d becomes [0-9]'], $optimization->changes);
    }

    #[Test]
    public function dropsAPassThatChangesWhatThePatternMatches(): void
    {
        // a wrong pass: a is not b, which PCRE finds, and the pass is left out
        $wrong = new class() implements NodePass {
            public function name(): string
            {
                return 'wrong';
            }

            public function rewrite(SyntaxNode $node, Step $step): SyntaxNode
            {
                return $node instanceof Literal && $node->codePoint === 0x61 ? new Literal(0x62) : $node;
            }
        };

        $optimization = Optimizer::default()->with($wrong)->optimize(RegularExpression::fromPattern('/a[0-9]/'));

        $this->assertSame('/a\\d/', (string) $optimization->optimized);
    }
}
