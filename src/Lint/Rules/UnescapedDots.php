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

    /**
     * example.com: a letter or a digit before the dot, the end of a host name after it.
     *
     * @param list<SyntaxNode> $items
     */
    private static function isHost(array $items, int $dot, string $word, int $length): bool
    {
        $before = $items[$dot - 1] ?? null;
        $next = $items[$dot + $length + 1] ?? null;

        return $dot > 1 && in_array($word, self::DOMAINS, true)
            && $before instanceof Literal && preg_match('{^[a-z0-9]$}iD', $before->value()) === 1
            && !$next instanceof CharacterClass && !$next instanceof CharacterType;
    }

    /**
     * .php$ or .(jpg|png)$.
     *
     * @param list<SyntaxNode> $items
     */
    private static function isFile(array $items, int $dot, string $word, int $length, Check $check): bool
    {
        if ($length === 0) {
            return self::extensions($items[$dot + 1] ?? null) && self::ends($items[$dot + 2] ?? null);
        }

        $next = $items[$dot + $length + 1] ?? null;

        // an end of the sequence is not one of the pattern when it is in a group
        return in_array($word, self::EXTENSIONS, true) && self::ends($next) && ($next !== null || $check->context->atEnd());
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

            if (self::isHost($node->items, $index, $word, $length) || self::isFile($node->items, $index, $word, $length, $check)) {
                $this->report([$item, ...array_slice($node->items, $index + 1, max($length, 1))], $check);
            }
        }
    }

    /**
     * @param non-empty-list<SyntaxNode> $pieces the dot with what it is before: .com
     */
    private function report(array $pieces, Check $check): void
    {
        $part = implode('', array_map(strval(...), $pieces));
        [$from, $to] = [$check->at($pieces[0]), $check->at($pieces[count($pieces) - 1])];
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
