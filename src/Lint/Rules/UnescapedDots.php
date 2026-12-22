<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\NodeRule;
use EugeneErg\RegularExpression\Syntax\Nodes\Assertion;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterClass;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Group;
use EugeneErg\RegularExpression\Syntax\Nodes\Literal;
use EugeneErg\RegularExpression\Syntax\Nodes\Sequence;
use EugeneErg\RegularExpression\Syntax\Nodes\SyntaxNode;

use function array_slice;
use function count;
use function in_array;
use function preg_match;
use function strlen;
use function strtolower;

/**
 * /example.com/, /.php$/: the dot of a host or of a file's extension, which takes any character as written.
 */
final class UnescapedDots implements NodeRule
{
    /**
     * the ends of host names that are no words of their own.
     */
    private const DOMAINS = ['com', 'org', 'net', 'edu', 'gov', 'io'];

    private const EXTENSIONS = [
        'php', 'phtml', 'phar', 'inc', 'tpl', 'twig', 'js', 'mjs', 'ts', 'css', 'scss', 'less', 'html', 'htm', 'xml', 'xsd', 'json', 'yml', 'yaml',
        'neon', 'ini', 'env', 'lock', 'log', 'txt', 'md', 'csv', 'sql', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'gz', 'tar', 'tgz', 'rar', 'jpg',
        'jpeg', 'png', 'gif', 'svg', 'webp', 'ico', 'bmp', 'woff', 'ttf', 'mp3', 'mp4', 'exe', 'dll', 'sh', 'bat', 'po', 'mo',
    ];

    /**
     * The word the items start with, and how many of them it is.
     *
     * @param array<SyntaxNode> $items
     *
     * @return array{string, int}
     */
    private static function word(array $items): array
    {
        $word = '';

        foreach ($items as $item) {
            if (!$item instanceof Literal || preg_match('{^[A-Za-z0-9]$}D', $item->value()) !== 1) {
                break;
            }

            $word .= $item->value();
        }

        return [strtolower($word), strlen($word)];
    }

    private static function ends(SyntaxNode|null $node): bool
    {
        return $node === null || $node instanceof Assertion && in_array($node->text, ['$', '\\z', '\\Z', '\\b'], true);
    }

    /**
     * (jpg|png): each branch an extension.
     */
    private static function extensions(SyntaxNode|null $node): bool
    {
        if (!$node instanceof Group || !in_array($node->kind, [Group::CAPTURING, Group::NON_CAPTURING], true)) {
            return false;
        }

        foreach ($node->body->branches as $branch) {
            [$word, $length] = self::word($branch->items);

            if ($length !== count($branch->items) || !in_array($word, self::EXTENSIONS, true)) {
                return false;
            }
        }

        return true;
    }

    public function codes(): array
    {
        return ['dot.unescaped'];
    }

    public function checkNode(SyntaxNode $node, Check $check): void
    {
        if (!$node instanceof Sequence) {
            return;
        }

        foreach ($node->items as $index => $item) {
            if (!$item instanceof CharacterType || $item->type !== CharacterType::DOT) {
                continue;
            }

            [$word, $length] = self::word(array_slice($node->items, $index + 1));
            $next = $node->items[$index + $length + 1] ?? null;
            $before = $node->items[$index - 1] ?? null;
            $named = $before instanceof Literal && preg_match('{^[a-z0-9]$}iD', $before->value()) === 1;
            $host = $named && $index > 1 && in_array($word, self::DOMAINS, true) && !$next instanceof CharacterClass && !$next instanceof CharacterType;
            // an end of the sequence is not one of the pattern when it is in a group
            $end = $next !== null || $check->context->atEnd();
            $file = $end && self::ends($next) && in_array($word, self::EXTENSIONS, true)
                || $length === 0 && self::extensions($node->items[$index + 1] ?? null) && self::ends($node->items[$index + 2] ?? null);

            if ($host || $file) {
                // the dot with what it is before: .com
                $last = $node->items[$index + max($length, 1)];
                $part = '';

                foreach (array_slice($node->items, $index, max($length, 1) + 1) as $piece) {
                    $part .= $piece;
                }

                [$from, $to] = [$check->at($item), $check->at($last)];
                $check->report(
                    'dot.unescaped',
                    Finding::WARNING,
                    'its dot is any character: a dot is written \\.',
                    $part,
                    '\\' . $part,
                    $from === null || $to === null ? null : [$from[0], $to[0] + $to[1] - $from[0]],
                );
            }
        }
    }
}
