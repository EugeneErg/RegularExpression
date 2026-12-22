<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Context;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Position;
use EugeneErg\RegularExpression\Syntax\Transformer;
use EugeneErg\RegularExpression\Syntax\Walker;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Where the parser found each node of a tree.
 *
 * @internal
 */
final class PositionsTest extends TestCase
{
    /**
     * Each node of the tree as written, with its offset and length in characters.
     *
     * @return list<string>
     */
    private static function written(Pattern $tree, string $modifiers = ''): array
    {
        $found = [];
        Walker::walk($tree, static function (SyntaxNode $node) use ($tree, &$found): void {
            $position = $tree->positions->of($node);
            $found[] = $position === null ? '-' : $position->offset . '+' . $position->length . ' ' . $position->text;
        }, $modifiers);

        return $found;
    }

    #[Test]
    public function knowsWhereEachNodeWasWrittenInCharacters(): void
    {
        $regex = RegularExpression::fromPattern('/^пр(?>a|b)c++$/u');

        $this->assertSame([
            '0+14 ^пр(?>a|b)c++$', '0+14 ^пр(?>a|b)c++$', '0+1 ^', '1+1 п', '2+1 р', '3+7 (?>a|b)', '6+3 a|b',
            '6+1 a', '6+1 a', '8+1 b', '8+1 b', '10+3 c++', '10+1 c', '13+1 $',
        ], self::written($regex->syntaxTree(), $regex->modifiers));

        $cyrillic = $regex->syntaxTree()->positions->of($regex->syntaxTree()->body->branches[0]->items[2]);
        $this->assertInstanceOf(Position::class, $cyrillic);
        $this->assertSame([2, 1, 3, 2], [$cyrillic->offset, $cyrillic->length, $cyrillic->byteOffset, $cyrillic->byteLength]);
    }

    #[Test]
    public function countsBytesInAPatternThatIsNotUtf8(): void
    {
        $regex = new RegularExpression("\xFFa+");
        $repeat = $regex->syntaxTree()->body->branches[0]->items[1];

        $this->assertSame('1+2 a+', ($p = $regex->syntaxTree()->positions->of($repeat)) === null ? null : $p->offset . '+' . $p->length . ' ' . $p->text);
    }

    #[Test]
    public function placesWhatFollowsLettersInAPatternWithoutU(): void
    {
        $regex = RegularExpression::fromPattern('/é[a-z]é/');
        $items = $regex->syntaxTree()->body->branches[0]->items;
        $class = $regex->syntaxTree()->positions->of($items[2]);
        $last = $regex->syntaxTree()->positions->of($items[4]);

        $this->assertInstanceOf(Position::class, $class);
        $this->assertSame([2, 5, 2, 5, '[a-z]'], [$class->offset, $class->length, $class->byteOffset, $class->byteLength, $class->text]);
        $this->assertSame("\xA9", $last?->text);
    }

    #[Test]
    public function placesTheCharactersOfQuotesNumbersAndRanges(): void
    {
        $regex = RegularExpression::fromPattern('/\\Qab\\E{2}[x-z\\d-]\\1234/');
        $tree = $regex->syntaxTree();
        $items = $tree->body->branches[0]->items;
        $text = static fn (SyntaxNode|ClassItem $node): string|null => $tree->positions->of($node)?->text;

        $this->assertSame('a', $text($items[0]));
        $this->assertInstanceOf(Quantified::class, $items[1]);
        $this->assertSame('b\\E{2}', $text($items[1]), 'a repeat of \\Q…\\E repeats its last character');

        $class = $items[2];
        $this->assertInstanceOf(CharacterClass::class, $class);
        $this->assertSame(['x-z', '\\d', '-'], array_map($text, $class->items));

        $this->assertSame(['\\123', '4'], [$text($items[3]), $text($items[4])], 'an octal code and the digit after it');
    }

    #[Test]
    public function aNodeBuiltLaterHasNoPosition(): void
    {
        $regex = RegularExpression::fromPattern('/ab+/');
        $tree = Transformer::transform($regex->syntaxTree(), static fn (SyntaxNode $node): SyntaxNode => $node instanceof Literal && $node->codePoint === 0x61 ? new Literal(0x41) : $node);
        $items = $tree->body->branches[0]->items;

        $this->assertNull($tree->positions->of($items[0]), 'built by the callable');
        $repeat = $regex->syntaxTree()->body->branches[0]->items[1];
        $this->assertInstanceOf(Quantified::class, $repeat);
        $this->assertSame('b', $tree->positions->of($repeat->node)?->text, 'kept as it was');
        $this->assertNull((new Pattern($tree->body))->positions->of($items[1]), 'a tree built by hand knows nothing');
    }

    #[Test]
    public function placesTheStartOptions(): void
    {
        $tree = RegularExpression::fromPattern('/(*UTF)(*CRLF)a/')->syntaxTree();

        $this->assertSame('(*CRLF)', $tree->positions->of($tree->options[1])?->text);
        $this->assertSame(13, $tree->positions->of($tree->body)?->offset);
    }

    #[Test]
    public function walksWithPositionsInExtendedMode(): void
    {
        $regex = RegularExpression::fromPattern("/a  # one\n  b+/x");
        $positions = [];
        Walker::walk($regex->syntaxTree(), static function (SyntaxNode $node, Context $context) use ($regex, &$positions): void {
            if ($node instanceof Quantified) {
                $positions[] = $regex->syntaxTree()->positions->of($node)?->offset;
            }
        }, $regex->modifiers);

        $this->assertSame([11], $positions);
    }
}
