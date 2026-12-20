<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax;

use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\PegParser\Parser;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Text\Utf8;

use function preg_match;
use function str_contains;
use function version_compare;

/**
 * A pattern read into its syntax tree, without compiling it: a part of a pattern may name groups
 * that only the whole has.
 *
 * @internal
 */
final class Reader
{
    /**
     * @param string $version read as this PCRE2 version does, such as "10.43"
     *
     * @throws RegularExpressionException the pattern could not be read
     */
    public static function read(string $pattern, string $modifiers, string $version, string $shown): Pattern
    {
        $utf = self::isUtf($pattern, $modifiers);
        $mode = str_contains($modifiers, 'x') ? PcreGrammar::MODE_EXTENDED : PcreGrammar::MODE_NORMAL;
        // the grammar reads UTF-8: a pattern of bytes is read as Latin-1, one character per byte
        $source = $utf ? $pattern : Utf8::fromLatin1($pattern);

        try {
            $root = (new Parser(PcreGrammar::grammar($mode, version_compare($version, '10.43', '>='))))->parse($source);
        } catch (ParseException $exception) {
            throw new RegularExpressionException('Cannot read the pattern ' . $shown . ': ' . $exception->getMessage(), 0, previous: $exception);
        }

        return (new SyntaxTreeBuilder($utf, str_contains($modifiers, 'n')))->build($root);
    }

    /**
     * Whether characters are UTF-8 code points: the u modifier or (*UTF) at the start.
     */
    public static function isUtf(string $pattern, string $modifiers): bool
    {
        return str_contains($modifiers, 'u')
            || preg_match('{^(?:\\(\\*[A-Z_0-9=]++\\))*?\\(\\*UTF8?\\)}', $pattern) === 1;
    }
}
