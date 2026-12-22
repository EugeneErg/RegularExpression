<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint\Rules;

use EugeneErg\RegularExpression\Lint\Check;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\PatternRule;
use EugeneErg\RegularExpression\Pcre\PhpRange;
use EugeneErg\RegularExpression\Pcre\Requirements;
use EugeneErg\RegularExpression\RegularExpressionException;

use function sprintf;

/**
 * What of a pattern some PHP versions a project runs on refuse, or read otherwise. It is not among the rules of
 * Linter::default(), which does not know the versions:
 *
 *     Linter::default()->with(new PhpVersions(PhpRange::of('>=8.1')));
 *
 * It judges by the PCRE2 each PHP brings; a pattern the running PHP refuses is not a RegularExpression to judge.
 */
final class PhpVersions implements PatternRule
{
    /**
     * the modifiers newer than PHP 7.3.
     */
    private const MODIFIERS = ['n' => '8.2', 'r' => '8.4'];

    /**
     * what PCREs before read otherwise instead of refusing it: the default rules tell of these.
     */
    private const READ_OTHERWISE = '{as quantifiers \\(text before\\)}';

    public function __construct(private readonly PhpRange $range)
    {
    }

    public function codes(): array
    {
        return ['php.refused', 'php.meaningChanges'];
    }

    public function checkPattern(Check $check): void
    {
        $regex = $check->scope->regex;

        try {
            $needs = (new Requirements())->of($regex);
        } catch (RegularExpressionException) {
            return;
        }

        foreach ($needs as $feature => $pcre) {
            $refused = $this->range->before($pcre);

            if ($refused !== [] && preg_match(self::READ_OTHERWISE, $feature) !== 1) {
                $check->report('php.refused', Finding::ERROR, sprintf(
                    'PHP %s refuses it with its own PCRE: %s came with PCRE2 %s',
                    PhpRange::words($refused),
                    $feature,
                    $pcre,
                ), $regex->pattern);
            }
        }

        foreach (self::MODIFIERS as $modifier => $php) {
            $refused = $this->range->beforePhp($php);

            if ($refused !== [] && str_contains($regex->modifiers, $modifier)) {
                $check->report('php.refused', Finding::ERROR, sprintf('PHP %s refuses it: the modifier %s came with PHP %s', PhpRange::words($refused), $modifier, $php), $modifier);
            }
        }

        $refused = $this->range->beforePhp('8.2');

        if ($refused !== [] && str_contains($regex->pattern, "\0")) {
            $check->report('php.refused', Finding::ERROR, sprintf('PHP %s refuses it: a NUL byte in a pattern is taken since PHP 8.2; \\0 is taken by all', PhpRange::words($refused)), "\0", '\\0');
        }

        // \w under u takes marks and connectors since 10.43, and \b with it
        if ($this->range->crosses('10.43') && str_contains($regex->modifiers, 'u')
            && preg_match('{(?<!\\\\)(?:\\\\\\\\)*+(\\\\[wWbB]|\\[:\\^?word:\\])}', $regex->pattern, $word) === 1) {
            $check->report('php.meaningChanges', Finding::INFO, sprintf(
                '%s with u takes combining marks and connecting punctuation as word characters since PCRE2 10.43: in PHP %s it does not, later it does',
                $word[1],
                PhpRange::words($this->range->before('10.43')),
            ), $word[1]);
        }
    }
}
