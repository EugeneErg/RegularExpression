<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Alternation;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\ExtendedCharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\OptionSetting;
use EugeneErg\RegularExpression\Syntax\Nodes\Quantified;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;
use EugeneErg\RegularExpression\Syntax\Nodes\UnicodeProperty;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;

use function in_array;

use const PCRE_VERSION;

/**
 * The PCRE2 versions a pattern needs: for each piece of syntax it uses, the release that brought it
 * (from PCRE2's ChangeLog). PHP 7.3 came with PCRE2 10.32, PHP 8.3 with 10.42; a PHP built against the
 * system library has that one: PCRE_VERSION says which.
 *
 * @internal
 */
final class VersionRequirements
{
    /**
     * spellings the syntax tree does not keep: found in the text of the pattern, outside escapes and classes.
     */
    private const SPELLINGS = [
        '{\\(\\*(?:pla|plb|nla|nlb|positive_lookahead|positive_lookbehind|negative_lookahead|negative_lookbehind|atomic):}' => ['10.33', 'alphabetic assertion names: (*pla:…), (*atomic:…)'],
        '{\\(\\?<?\\*}' => ['10.35', '(?*…) and (?<*…) for non-atomic assertions'],
        '{\\\\g\\{\\+}' => ['10.23', 'forward relative backreferences: \\g{+1}'],
    ];

    /**
     * @var array<string, string> feature => the version that brought it
     */
    private array $found = [];

    /**
     * The installed PCRE2 version: "10.42".
     */
    public static function installed(): string
    {
        return explode(' ', PCRE_VERSION)[0];
    }

    /**
     * Each piece of syntax the pattern uses that not every PCRE2 has, with the version that brought it.
     *
     * @return array<string, string> feature => version, the newest first
     *
     * @throws RegularExpressionException
     */
    public function of(RegularExpression $regex): array
    {
        $this->found = [];
        $tree = $regex->syntaxTree();

        foreach ($tree->options as $option) {
            if (preg_match('{^(?:TURKISH_CASING|CASELESS_RESTRICT)$}', $option->name) === 1) {
                $this->add('10.45', 'start options (*TURKISH_CASING) and (*CASELESS_RESTRICT)');
            } elseif (preg_match('{^LIMIT_(?:DEPTH|HEAP)=}', $option->name) === 1) {
                $this->add('10.30', 'start options (*LIMIT_DEPTH=…) and (*LIMIT_HEAP=…)');
            }
        }

        $this->visit($tree->body);
        $this->spellings($regex->pattern, str_contains($regex->modifiers, 'x'));

        // {,3} and spaces in braces are quantifiers since 10.43, text before: read both ways
        if (version_compare(self::installed(), '10.43', '>=')
            && (string) $regex->syntaxTree('10.42') !== (string) $regex->syntaxTree('10.43')) {
            $this->add('10.43', '{,n} and spaces inside braces as quantifiers (text before)');
        }

        uasort($this->found, static fn (string $a, string $b): int => version_compare($b, $a));

        return $this->found;
    }

    private function add(string $version, string $feature): void
    {
        $this->found[$feature] = $version;
    }

    private function visit(SyntaxNode $node): void
    {
        match (true) {
            $node instanceof Subroutine && $node->returns !== [] => $this->add('10.47', 'calls that return groups: (?1(2,3))'),
            $node instanceof ExtendedCharacterClass => $this->add('10.45', 'extended classes (?[…])'),
            $node instanceof Group && $node->kind === Group::SCAN_SUBSTRING => $this->add('10.45', 'scan substrings (*scs:…)'),
            $node instanceof Group && in_array($node->kind, [Group::NON_ATOMIC_LOOKAHEAD, Group::NON_ATOMIC_LOOKBEHIND], true) => $this->add('10.34', 'non-atomic assertions (*napla:…)'),
            $node instanceof Group && in_array($node->kind, [Group::SCRIPT_RUN, Group::ATOMIC_SCRIPT_RUN], true) => $this->add('10.33', 'script runs (*sr:…)'),
            $node instanceof Verb && $node->argument !== null && in_array($node->name, ['ACCEPT', 'FAIL', 'F', 'COMMIT'], true) => $this->add('10.32', 'names on (*ACCEPT), (*FAIL) and (*COMMIT)'),
            $node instanceof UnicodeProperty => $this->property($node),
            $node instanceof CharacterClass => array_map(fn ($item) => $item instanceof UnicodeProperty ? $this->property($item) : null, $node->items),
            default => null,
        };

        if ($node instanceof OptionSetting || $node instanceof Group) {
            $this->options($node->on . $node->off, $node->reset);
        }

        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Quantified => [$node->node],
            $node instanceof Group => [$node->body],
            $node instanceof Conditional => $node->condition instanceof Group ? [$node->condition, $node->body] : [$node->body],
            default => [],
        };

        foreach ($children as $child) {
            $this->visit($child);
        }
    }

    private function options(string $letters, bool $reset): void
    {
        if ($reset) {
            $this->add('10.32', '(?^) to unset the options');
        }

        if (preg_match('{[ra]}', $letters) === 1) {
            $this->add('10.43', 'options r and a: (?r), (?aD)');
        }

        if (str_contains($letters, 'n') || str_contains($letters, 'xx')) {
            $this->add('10.30', 'options n and xx: (?n), (?xx)');
        }
    }

    private function property(UnicodeProperty $property): void
    {
        if (preg_match('{[:=]|^(?:Bidi|bc\\b|bidi)}i', $property->name) === 1) {
            $this->add('10.40', 'script and Bidi_Class properties: \\p{script:…}, \\p{scx:…}, \\p{Bidi_Class:…}');
        }
    }

    /**
     * Spellings the tree does not keep, found outside escapes, \Q…\E, classes and, with x, comments.
     */
    private function spellings(string $pattern, bool $extended): void
    {
        if (preg_match('{\\\\N\\{U\\+}', $pattern) === 1) {
            $this->add('10.32', '\\N{U+…}');
        }

        // the text with escapes, quoted text, classes and comments blanked out, \g{+ kept
        $plain = (string) preg_replace(
            [
                '{\\\\Q.*?(?:\\\\E|$)}s',
                '{\\\\(?!g\\{\\+).}s',
                '{\\[\\^?\\]?(?:\\[:\\^?\\w+:\\]|\\\\.|[^\\]])*\\]}s',
                ...($extended ? ['{#[^\\n]*}'] : []),
            ],
            ' ',
            $pattern,
        );

        foreach (self::SPELLINGS as $spelling => [$version, $feature]) {
            if (preg_match($spelling, $plain) === 1) {
                $this->add($version, $feature);
            }
        }
    }
}
