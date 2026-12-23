<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Guard;

use EugeneErg\RegularExpression\ReDoS\Detector;
use EugeneErg\RegularExpression\ReDoS\Vulnerability;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\RegularExpression\Syntax\Nodes\Callout;
use EugeneErg\RegularExpression\Syntax\Nodes\CharacterType;
use EugeneErg\RegularExpression\Syntax\Nodes\Conditional;
use EugeneErg\RegularExpression\Syntax\Nodes\Subroutine;
use EugeneErg\RegularExpression\Syntax\Nodes\Verb;
use EugeneErg\RegularExpression\Syntax\Walker;
use EugeneErg\RegularExpression\Text\Utf8;

use function preg_match;
use function preg_replace;
use function sprintf;
use function str_contains;
use function str_split;
use function trim;

/**
 * Patterns written by the users of an application: a filter in an admin panel, a rule of an alert, a search.
 * Such a pattern may be mistaken, and may be made to keep the server busy.
 *
 *     $guard = new PatternGuard();
 *     $regex = $guard->accept($_POST['filter']);   // a RegularExpression, or a RejectedPatternException
 *     $regex->matches($name);                      // throws where PCRE gives up, as preg_match() does not
 *
 * No check finds every slow pattern: keep PCRE's own limits (pcre.backtrack_limit) and match texts of a
 * bounded length.
 */
final readonly class PatternGuard
{
    /**
     * @param bool $delimited the pattern has delimiters and modifiers: /a+/i; false: it is a+ alone
     * @param string $modifiers with delimiters, those that may be used; without, those the pattern gets
     * @param int $maxLength the most characters
     * @param bool $advanced take recursion, verbs, callouts, start options and \C too: they are seldom meant by
     *                       those who fill in a form, and make most of what surprises
     * @param float $reDoSSeconds how long to look for an input PCRE gives up on; 0 leaves it out
     * @param bool $jit let PCRE compile the pattern to machine code. Errors in its JIT let a pattern made for them write
     *                  past PCRE's memory, one of them in every release before PCRE2 10.49, and PHP brings 10.44 or older.
     *                  Without the JIT the pattern gets (*NO_JIT), and long texts are matched slower
     * @param int $textLength the bytes of the texts it is to match: a pattern is refused when one so long can be too
     *                        much for PCRE
     */
    public function __construct(
        private bool $delimited = true,
        private string $modifiers = 'imsxuD',
        private int $maxLength = 500,
        private bool $advanced = false,
        private float $reDoSSeconds = 0.5,
        private bool $jit = false,
        private int $textLength = Vulnerability::TEXT,
    ) {
    }

    /**
     * The pattern, ready to be used.
     *
     * @throws RejectedPatternException
     */
    public function accept(string $pattern): RegularExpression
    {
        $result = $this->read($pattern);

        return $result instanceof Rejection ? throw new RejectedPatternException($result) : $result;
    }

    /**
     * What is wrong with the pattern; null when nothing is.
     */
    public function check(string $pattern): Rejection|null
    {
        $result = $this->read($pattern);

        return $result instanceof Rejection ? $result : null;
    }

    private function read(string $pattern): RegularExpression|Rejection
    {
        // the checks run the pattern too
        $jit = $this->jit ? false : ini_set('pcre.jit', '0');

        try {
            return $this->judge($pattern);
        } finally {
            if ($jit !== false) {
                ini_set('pcre.jit', $jit);
            }
        }
    }

    private function judge(string $pattern): RegularExpression|Rejection
    {
        if (trim($pattern) === '') {
            return new Rejection(Reason::Blank, 'The pattern is empty.');
        }

        if (preg_match('//u', $pattern) !== 1) {
            return new Rejection(Reason::Encoding, 'The pattern is not UTF-8.');
        }

        // before anything reads it
        if (Utf8::length($pattern) > $this->maxLength) {
            return new Rejection(Reason::TooLong, sprintf('The pattern is longer than %d characters.', $this->maxLength));
        }

        try {
            $regex = $this->delimited ? RegularExpression::fromPattern($pattern) : new RegularExpression($pattern, $this->modifiers);
            $rejection = $this->modifier($regex) ?? $this->construct($regex);
        } catch (RegularExpressionException $exception) {
            return new Rejection(Reason::Invalid, 'The pattern is not valid: ' . preg_replace('{^preg_match\\(\\): (?:Compilation failed: )?}', '', $exception->getMessage()) . '.');
        }

        return $rejection ?? $this->reDoS($regex)
            ?? ($this->jit ? $regex : new RegularExpression('(*NO_JIT)' . $regex->pattern, $regex->modifiers, $regex->openDelimiter));
    }

    private function modifier(RegularExpression $regex): Rejection|null
    {
        if (!$this->delimited || $regex->modifiers === '') {
            return null;
        }

        foreach (str_split($regex->modifiers) as $modifier) {
            if (!str_contains($this->modifiers, $modifier)) {
                return new Rejection(Reason::Modifier, sprintf('The modifier %s cannot be used here.', $modifier), $modifier);
            }
        }

        return null;
    }

    /**
     * @throws RegularExpressionException
     */
    private function construct(RegularExpression $regex): Rejection|null
    {
        if ($this->advanced) {
            return null;
        }

        $tree = $regex->syntaxTree();
        $found = $tree->options === [] ? null : (string) $tree->options[0];

        if ($found === null) {
            Walker::any($tree->body, static function (object $node) use (&$found): bool {
                if ($node instanceof Subroutine || $node instanceof Verb || $node instanceof Callout
                    || $node instanceof CharacterType && $node->type === 'C'
                    || $node instanceof Conditional && $node->condition === 'DEFINE') {
                    $found = (string) $node;
                }

                return $found !== null;
            });
        }

        return $found === null ? null : new Rejection(Reason::Construct, sprintf('%s cannot be used here.', $found), $found);
    }

    /**
     * @throws RegularExpressionException
     */
    private function reDoS(RegularExpression $regex): Rejection|null
    {
        $found = array_values(array_filter(
            $this->reDoSSeconds > 0 ? (new Detector())->find($regex, $this->reDoSSeconds) : [],
            fn (Vulnerability $vulnerability): bool => $vulnerability->isLikely($this->textLength),
        ));

        return $found === [] ? null : new Rejection(
            Reason::ReDoS,
            sprintf('The pattern can take too long on some texts because of %s; %s avoids it.', $found[0]->part, $found[0]->fix),
            $found[0]->part,
        );
    }
}
