<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Automata\Comparer;
use EugeneErg\RegularExpression\Diagram\Diagram;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\Explain\Explainer;
use EugeneErg\RegularExpression\Format\Formatter;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\Optimize\Optimizer;
use EugeneErg\RegularExpression\Pcre\Requirements;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\Backreference;
use EugeneErg\RegularExpression\Syntax\Nodes\Callout;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\ClassItem;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\ExtendedCharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\Nodes\PosixClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Range;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\StartOption;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Syntax\Transformer;
use EugeneErg\RegularExpression\Syntax\Walker;
use EugeneErg\RegularExpression\Transpile\Dialect;
use EugeneErg\RegularExpression\Transpile\Transpiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function array_filter;
use function array_keys;
use function array_map;
use function basename;
use function class_exists;
use function get_object_vars;
use function glob;
use function is_array;
use function sort;
use function version_compare;

use const PCRE_VERSION;

/**
 * A kind of node is told from the others in many places: a new one that a place forgets falls into its
 * default silently. Here every kind has a pattern, and every place reads it.
 *
 * @internal
 */
final class NodesTest extends TestCase
{
    /**
     * a pattern with each kind, and the PCRE2 it needs. A new kind must be added here.
     */
    private const PATTERNS = [
        Alternation::class => ['/a|b/', '10.30'],
        Assertion::class => ['/^\\bab$/', '10.30'],
        Backreference::class => ['/(a)\\1/', '10.30'],
        Callout::class => ['/a(?C1)b/', '10.30'],
        CharacterClass::class => ['/[ab]/', '10.30'],
        CharacterType::class => ['/\\d./', '10.30'],
        Conditional::class => ['/(?(?=(a))a|b)(?(1)c|d)/', '10.30'],
        ExtendedCharacterClass::class => ['/(?[[a-z] - [b]])/', '10.45'],
        Group::class => ['/(?<name>a)(?:b)(?=c)c/', '10.30'],
        Literal::class => ['/a/', '10.30'],
        OptionSetting::class => ['/a(?i)b/', '10.30'],
        Pattern::class => ['/a/', '10.30'],
        PosixClass::class => ['/[[:alpha:]]/', '10.30'],
        Quantified::class => ['/a{2,3}/', '10.30'],
        Range::class => ['/[a-f]/', '10.30'],
        Sequence::class => ['/ab/', '10.30'],
        StartOption::class => ['/(*CRLF)a/', '10.30'],
        Subroutine::class => ['/(a)(?1)/', '10.30'],
        UnicodeProperty::class => ['/\\p{Lu}/u', '10.30'],
        Verb::class => ['/a(*PRUNE)b/', '10.30'],
    ];

    /**
     * The nodes a node holds, whatever its properties are called.
     *
     * @return list<SyntaxNode>
     */
    private static function held(SyntaxNode $node): array
    {
        $held = [];

        foreach (get_object_vars($node) as $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                if ($item instanceof SyntaxNode && !$node instanceof CharacterClass) {
                    $held[] = $item;
                }
            }
        }

        return $held;
    }

    #[Test]
    public function everyKindHasAPattern(): void
    {
        $kinds = array_filter(
            array_map(
                static fn (string|false $file): string => 'EugeneErg\\RegularExpression\\Syntax\\Nodes\\' . basename((string) $file, '.php'),
                (array) glob(__DIR__ . '/../src/Syntax/Nodes/*.php'),
            ),
            class_exists(...),
        );
        $known = array_keys(self::PATTERNS);
        sort($kinds);
        sort($known);
        $this->assertSame($kinds, $known);
    }

    #[Test]
    #[DataProvider('patterns')]
    public function theWalkFindsEveryNodeInside(string $pattern): void
    {
        $tree = RegularExpression::fromPattern($pattern)->syntaxTree();
        $this->assertSame([$tree->body], Walker::children($tree));
        Walker::any($tree->body, function (SyntaxNode|ClassItem $node): bool {
            if ($node instanceof SyntaxNode) {
                $this->assertSame(self::held($node), Walker::children($node), $node::class . ' holds nodes that Walker::children() does not give');
            }

            return false;
        });
        $this->assertSame((string) $tree, (string) Transformer::transform($tree, static fn (SyntaxNode $node): SyntaxNode => $node));
    }

    #[Test]
    #[DataProvider('patterns')]
    public function everyToolReadsIt(string $pattern): void
    {
        $regex = RegularExpression::fromPattern($pattern);
        $text = (new StringGenerator())->generate($regex);
        $this->assertSame(1, preg_match($pattern, $text));
        $this->assertNotSame('', (new Explainer())->explain($regex));
        $this->assertStringContainsString('<svg', (new Diagram())->svg($regex));
        $this->assertSame(1, preg_match((string) (new Formatter(20, true))->format($regex), $text));
        $this->assertSame(1, preg_match((string) Optimizer::default()->optimize($regex)->optimized, $text));
        $this->assertNotSame('', (new Requirements())->minimum($regex));
        $this->assertNotFalse((new Comparer())->same($regex, $regex)->holds);
        Linter::default()->lint($regex);

        foreach (Dialect::cases() as $dialect) {
            try {
                $this->assertNotSame('', (new Transpiler())->transpile($regex, $dialect)->pattern);
            } catch (UntranslatableException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function patterns(): iterable
    {
        foreach (self::PATTERNS as $class => [$pattern, $needed]) {
            if (version_compare(PCRE_VERSION, $needed, '>=')) {
                yield basename(str_replace('\\', '/', $class)) => [$pattern];
            }
        }
    }
}
