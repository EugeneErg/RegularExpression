<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Context;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Transformer;
use EugeneErg\RegularExpression\Syntax\Visitor;
use EugeneErg\RegularExpression\Syntax\Walker;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function ord;

/**
 * @internal
 */
final class TreeApiTest extends TestCase
{
    /**
     * The contexts of the literals of a pattern, by their text.
     *
     * @return array<string, Context>
     */
    private static function literals(string $pattern): array
    {
        $regex = RegularExpression::fromPattern($pattern);
        $found = [];
        Walker::walk($regex->syntaxTree(), static function (SyntaxNode $node, Context $context) use (&$found): void {
            if ($node instanceof Literal) {
                $found[(string) $node] = $context;
            }
        }, $regex->modifiers);

        return $found;
    }

    /**
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('provideKnowsTheOptionsInEffectCases')]
    public function knowsTheOptionsInEffect(string $pattern, array $expected): void
    {
        $options = [];

        foreach (self::literals($pattern) as $text => $context) {
            $options[$text] = $context->options;
        }

        $this->assertSame($expected, $options);
    }

    /**
     * @return iterable<string, array{string, array<string, string>}>
     */
    public static function provideKnowsTheOptionsInEffectCases(): iterable
    {
        yield 'modifiers' => ['/a/im', ['a' => 'im']];

        yield 'a setting, for the rest of the sequence' => ['/a(?i)b/', ['a' => '', 'b' => 'i']];

        yield 'a setting, for later branches of its group' => ['/(a(?i)b|c)d/', ['a' => '', 'b' => 'i', 'c' => 'i', 'd' => '']];

        yield 'a group with options, for the group' => ['/(?i:a(?-i)b)c/s', ['a' => 'is', 'b' => 's', 'c' => 's']];

        yield '(?^) unsets imnsx, not U' => ['/(?^:a)b/imU', ['a' => 'U', 'b' => 'imU']];
    }

    #[Test]
    public function knowsWhereANodeStands(): void
    {
        $at = self::literals('/x(?=y)(?:z|(q)+)(?(1)r|s)t?/');

        $this->assertFalse($at['x']->atEnd());
        $this->assertTrue($at['y']->inLookaround);
        $this->assertTrue($at['q']->repeated);
        $this->assertFalse($at['z']->repeated);
        $this->assertFalse($at['r']->atEnd(), 'a condition is never the end');
        $this->assertTrue($at['t']->atEnd(), 'a repeat at most once can end the pattern');
        $this->assertSame('t?', (string) $at['t']->parent());
    }

    #[Test]
    public function knowsTheNeighbours(): void
    {
        $at = self::literals('/ab(c)d/');

        $this->assertNull($at['a']->previous());
        $this->assertSame('b', (string) $at['a']->next());
        $this->assertSame('(c)', (string) $at['d']->previous());
        $this->assertNull($at['c']->next(), 'alone in its group');
    }

    #[Test]
    public function entersBeforeAndLeavesAfter(): void
    {
        $visitor = new class() implements Visitor {
            /**
             * @var list<string>
             */
            public array $events = [];

            public function enter(SyntaxNode $node, Context $context): void
            {
                if ($node instanceof Group || $node instanceof Literal) {
                    $this->events[] = '+' . $node;
                }
            }

            public function leave(SyntaxNode $node, Context $context): void
            {
                if ($node instanceof Group || $node instanceof Literal) {
                    $this->events[] = '-' . $node;
                }
            }
        };
        Walker::walk(RegularExpression::fromPattern('/(a)b/')->syntaxTree(), $visitor);

        $this->assertSame(['+(a)', '+a', '-a', '-(a)', '+b', '-b'], $visitor->events);
    }

    #[Test]
    public function rebuildsWithNodesReplaced(): void
    {
        $regex = RegularExpression::fromPattern('/[0-9]+(?x:[0-9])x/');
        $tree = Transformer::transform($regex->syntaxTree(), static fn (SyntaxNode $node, Context $context): SyntaxNode|null => match (true) {
            $node instanceof CharacterClass && (string) $node === '[0-9]' && !$context->has('x') => new CharacterType('d'),
            $node instanceof Literal && (string) $node === 'x' => null,
            default => $node,
        }, $regex->modifiers);

        $this->assertSame('\\d+(?x:[0-9])', (string) $tree);
        $this->assertSame('[0-9]+(?x:[0-9])x', (string) $regex->syntaxTree(), 'the tree it was given is left as it was');
    }

    #[Test]
    public function givesTheNodesInsideRebuiltFirst(): void
    {
        $seen = [];
        Transformer::transform(RegularExpression::fromPattern('/(?:ab)+/')->syntaxTree(), static function (SyntaxNode $node) use (&$seen): SyntaxNode {
            if ($node instanceof Literal) {
                return new Literal(ord(strtoupper((string) $node)));
            }

            if ($node instanceof Quantified) {
                $seen[] = (string) $node;
            }

            return $node;
        });

        $this->assertSame(['(?:AB)+'], $seen);
    }

    #[Test]
    public function keepsTheTreeATree(): void
    {
        $this->expectException(LogicException::class);

        Transformer::transform(
            RegularExpression::fromPattern('/a/')->syntaxTree(),
            static fn (SyntaxNode $node): SyntaxNode => $node instanceof Sequence ? new Literal(0x62) : $node,
        );
    }
}
