<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use PhpToken;

use function in_array;
use function preg_match;
use function preg_split;
use function str_contains;

use const PREG_SPLIT_NO_EMPTY;
use const T_COMMENT;
use const T_DOC_COMMENT;

/**
 * The comments that leave findings out: "@regex-ignore" for all of a line, "@regex-ignore class.single, redos"
 * for those codes; on the line itself or the one above.
 *
 * @internal
 */
final class Ignored
{
    /**
     * @var array<int, list<string>> the codes left out on each line; none: all of them
     */
    private array $lines = [];

    public static function of(string $code): self
    {
        $ignored = new self();

        if (!str_contains($code, '@regex-ignore')) {
            return $ignored;
        }

        foreach (PhpToken::tokenize($code) as $token) {
            if (!$token->is([T_COMMENT, T_DOC_COMMENT]) || preg_match('{@regex-ignore(?![\\w-])[ \\t]*+((?:[a-zA-Z]+(?:\\.[a-zA-Z]+)?[ \\t]*+,?+[ \\t]*+)*+)}', $token->text, $match) !== 1) {
                continue;
            }

            $end = $token->line + substr_count(rtrim($token->text), "\n");
            $codes = preg_split('{[,\\s]++}', $match[1], -1, PREG_SPLIT_NO_EMPTY);

            foreach ([$end, $end + 1] as $line) {
                $ignored->lines[$line] = $codes === false ? [] : $codes;
            }
        }

        return $ignored;
    }

    public function covers(int $line, string $kind): bool
    {
        return isset($this->lines[$line]) && ($this->lines[$line] === [] || in_array($kind, $this->lines[$line], true));
    }
}
