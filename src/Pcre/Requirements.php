<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Pcre;

use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Lengths;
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

use function array_values;
use function in_array;
use function strlen;

use const PCRE_VERSION;

/**
 * The PCRE2 versions a pattern needs: for each piece of syntax it uses, the release that brought it
 * (from PCRE2's ChangeLog). PHP 7.3 came with PCRE2 10.32, PHP 8.3 with 10.42; a PHP built against the
 * system library has that one: PCRE_VERSION says which.
 *
 *     (new Requirements())->of(RegularExpression::fromPattern('/(*pla:a)(?1(2))/'));
 *     // ['calls that return groups: (?1(2,3))' => '10.47', 'alphabetic assertion names: …' => '10.33']
 *     (new Requirements())->minimum($regex);   // "10.47"
 */
final class Requirements
{
    /**
     * spellings the syntax tree does not keep: found in the text of the pattern, outside escapes and classes.
     */
    private const SPELLINGS = [
        '{\\(\\*(?:pla|plb|nla|nlb|positive_lookahead|positive_lookbehind|negative_lookahead|negative_lookbehind|atomic):}' => ['10.33', 'alphabetic assertion names: (*pla:…), (*atomic:…)'],
        '{\\(\\?<?\\*}' => ['10.35', '(?*…) and (?<*…) for non-atomic assertions'],
        '{\\\\g\\{\\+}' => ['10.23', 'forward relative backreferences: \\g{+1}'],
        '{\\(\\?\\(VERSION>?=\\d++\\.\\d{3}}' => ['10.47', 'VERSION conditions with three digits after the point'],
    ];

    /**
     * scripts by the PCRE2 release whose Unicode brought them: 16 in 10.45, 15 in 10.43, 14 in 10.39, 13 in 10.35.
     */
    private const SCRIPTS = [
        '10.45' => ['Garay', 'Gara', 'Gurung_Khema', 'Gukh', 'Kirat_Rai', 'Krai', 'Ol_Onal', 'Onao', 'Sunuwar', 'Sunu', 'Todhri', 'Todr', 'Tulu_Tigalari', 'Tutg'],
        '10.43' => ['Kawi', 'Nag_Mundari', 'Nagm'],
        '10.39' => ['Cypro_Minoan', 'Cpmn', 'Old_Uyghur', 'Ougr', 'Tangsa', 'Tnsa', 'Toto', 'Vithkuqi', 'Vith'],
        '10.35' => ['Chorasmian', 'Chrs', 'Dives_Akuru', 'Diak', 'Khitan_Small_Script', 'Kits', 'Yezidi', 'Yezi'],
    ];

    /**
     * @var array<string, string> feature => the version that brought it
     */
    private array $found = [];

    /**
     * the lengths of the parts, with calls and backreferences as long as their groups: PCRE needs each
     * branch of a lookbehind to have one length before 10.43, and works the lengths out the same way.
     */
    private Lengths|null $lengths = null;

    private bool $utf = false;

    /**
     * The installed PCRE2 version: "10.42".
     */
    public static function installed(): string
    {
        return explode(' ', PCRE_VERSION)[0];
    }

    /**
     * (b?c){0}: before 10.43 PCRE refused a part of variable length in a lookbehind even repeated no times.
     */
    private static function variableNotRepeated(SyntaxNode $node): bool
    {
        if ($node instanceof Quantified && $node->max === 0) {
            return $node->node->getMinLength() !== $node->node->getMaxLength();
        }

        $children = match (true) {
            $node instanceof Alternation => $node->branches,
            $node instanceof Sequence => $node->items,
            $node instanceof Quantified => [$node->node],
            $node instanceof Group => $node->isAssertion() ? [] : [$node->body],
            default => [],
        };

        foreach ($children as $child) {
            if (self::variableNotRepeated($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The oldest PCRE2 release that reads the pattern as the installed one does: "10.30" for a pattern
     * that needs nothing newer.
     *
     * @throws RegularExpressionException
     */
    public function minimum(RegularExpression $regex): string
    {
        return array_values($this->of($regex))[0] ?? '10.30';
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

        $this->lengths = Lengths::of($tree);
        $this->utf = $regex->isUtf();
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

        // apart from the match above: a non-atomic lookbehind can be of variable length too
        if ($node instanceof Group && in_array($node->kind, [Group::LOOKBEHIND, Group::NEGATIVE_LOOKBEHIND, Group::NON_ATOMIC_LOOKBEHIND], true)
            && array_filter($node->body->branches, $this->variable(...)) !== []) {
            $this->add('10.43', 'lookbehinds of variable length: (?<=ab?)');
        }

        if ($node instanceof Group && $node->name !== null && strlen($node->name) > 32) {
            $this->add('10.44', 'group names longer than 32 characters');
        }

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

    /**
     * Whether a branch of a lookbehind can have more than one length, as PCRE works it out: calls and
     * backreferences as long as their groups, (*ACCEPT) not shortening anything, \C one byte without UTF.
     */
    private function variable(Sequence $branch): bool
    {
        if (!$this->utf && str_contains((string) $branch, '\\C')) {
            try {
                $branch = (new RegularExpression(str_replace('\\C', '.', (string) $branch)))->syntaxTree()->body->branches[0];
            } catch (RegularExpressionException) {
                return false;
            }
        }

        // the node's own lengths do not know calls; the worked-out ones give up on (*ACCEPT): both must say so
        return $branch->getMinLength() !== $branch->getMaxLength() && $this->lengths?->min($branch) !== $this->lengths?->max($branch)
            || self::variableNotRepeated($branch);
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

        // \p{Kawi}, \p{sc=Kawi}, \p{scx:Kawi}: the script is after the last : or =
        $script = (string) preg_replace('{^.*[:=]}', '', str_replace([' ', "\t", '^'], '', $property->name));

        foreach (self::SCRIPTS as $version => $scripts) {
            if (in_array($script, $scripts, true)) {
                $this->add($version, 'scripts of a newer Unicode: \\p{' . $script . '}');
            }
        }
    }

    /**
     * Spellings the tree does not keep, found outside escapes, \Q…\E, classes and, with x, comments.
     */
    private function spellings(string $pattern, bool $extended): void
    {
        if (preg_match('{\\\\N\\{\\s*+U\\+}', $pattern) === 1) {
            $this->add('10.32', '\\N{U+…}');
        }

        // an escape not itself escaped: after an even number of backslashes
        $escape = '(?<!\\\\)(?:\\\\\\\\)*+\\\\';

        // \p{ L } was always allowed (spaces in property names are ignored), \p{ ^L } was not
        if (preg_match('~' . $escape . '(?:[xoNgk]\\{(?:[ \\t]|[^}]*?[ \\t]\\})|[pP]\\{[ \\t]++\\^)~', $pattern) === 1) {
            $this->add('10.43', 'spaces inside braces: \\x{ 41 }, \\p{ L }');
        }

        if (preg_match('~\\[(?:[^\\]\\\\]|\\\\.)*?' . $escape . 'k[<{\']~s', $pattern) === 1) {
            $this->add('10.45', '\\k in a character class, as a literal k');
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
