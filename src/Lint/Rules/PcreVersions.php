<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\RegularExpressionException;

use function sprintf;

/**
 * a{,3} and a{ 1, 3 }: text before PCRE2 10.43, a repeat since. PHP 8.4 brings 10.44, PHP 8.3 has 10.42.
 */
final class PcreVersions implements PatternRule
{
    public function codes(): array
    {
        return ['pcre.meaningChanges'];
    }

    public function checkPattern(Check $check): void
    {
        $source = $check->scope->regex->pattern;

        if (preg_match_all('{\\{(?:[ \\t]*+[0-9]*+[ \\t]*+,?[ \\t]*+[0-9]*+[ \\t]*+)\\}}', $source, $braces) < 1) {
            return;
        }

        try {
            $before = (string) $check->scope->regex->syntaxTree('10.42');
            $since = (string) $check->scope->regex->syntaxTree('10.43');
        } catch (RegularExpressionException) {
            return;
        }

        if ($before === $since) {
            return;
        }

        foreach (array_unique($braces[0]) as $brace) {
            if (preg_match('{^\\{(?:[0-9]++(?:,[0-9]*+)?+)\\}$}D', $brace) === 1 || preg_match('{[0-9]}', $brace) !== 1) {
                continue;
            }

            $plain = (string) preg_replace('{[ \\t]}', '', $brace);
            $check->report(
                'pcre.meaningChanges',
                Finding::WARNING,
                sprintf('%s is text before PCRE2 10.43 and a repeat since: PHP with its own PCRE reads it as text up to 8.3 and as a repeat from 8.4', $brace),
                $brace,
                str_replace('{,', '{0,', $plain),
            );
        }
    }
}
