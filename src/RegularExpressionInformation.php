<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use EugeneErg\PegParser\Exceptions\ParseException;
use EugeneErg\PegParser\Parser;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\Syntax\Nodes\Pattern;
use EugeneErg\RegularExpression\Syntax\PcreGrammar;
use EugeneErg\RegularExpression\Syntax\SyntaxTreeBuilder;
use Stringable;

use const PCRE_VERSION;

/**
 * What a pattern consists of: its syntax tree, its groups, the lengths it can match.
 *
 *     $info = RegularExpressionInformation::fromPattern('/(?<year>\d{4})-(\d\d)?/');
 *     $info->getGroups();     // [1 => 'year', 2 => null]
 *     $info->getMinLength();  // 5
 *     $info->getMaxLength();  // 7
 *     (string) $info;         // (?<year>\d{4})-(\d\d)?
 */
final readonly class RegularExpressionInformation implements Stringable
{
    public function __construct(public RegularExpression $regularExpression, public Pattern $tree)
    {
    }

    /**
     * The pattern written back from the tree, without delimiters and modifiers.
     */
    public function __toString(): string
    {
        return (string) $this->tree;
    }

    /**
     * @throws RegularExpressionException the pattern is not valid
     */
    public static function fromPattern(string $pattern): self
    {
        return self::fromRegularExpression(RegularExpression::fromPattern($pattern));
    }

    /**
     * @param string|null $pcreVersion read the pattern as this PCRE2 version does, such as "10.43"; the
     *                                 installed one by default. It matters for {,3} and spaces in braces:
     *                                 quantifiers since 10.43, text before.
     *
     * @throws RegularExpressionException the pattern could not be read
     */
    public static function fromRegularExpression(RegularExpression $regularExpression, string|null $pcreVersion = null): self
    {
        $pattern = $regularExpression->pattern;
        $modifiers = $regularExpression->modifiers;
        $utf = ($modifiers&RegularExpression::PCRE_UTF8) !== 0 || preg_match('{^(?:\\(\\*[A-Z_0-9=]++\\))*?\\(\\*UTF8?\\)}', $pattern) === 1;
        $mode = ($modifiers&RegularExpression::PCRE_EXTENDED) !== 0 ? PcreGrammar::MODE_EXTENDED : PcreGrammar::MODE_NORMAL;
        // the grammar reads UTF-8: a pattern of bytes is read as Latin-1, one character per byte
        $source = $utf ? $pattern : mb_convert_encoding($pattern, 'UTF-8', 'ISO-8859-1');

        try {
            $root = (new Parser(PcreGrammar::grammar($mode, version_compare($pcreVersion ?? explode(' ', PCRE_VERSION)[0], '10.43', '>='))))->parse($source);
        } catch (ParseException $exception) {
            throw new RegularExpressionException('Cannot read the pattern ' . $regularExpression . ': ' . $exception->getMessage(), 0, previous: $exception);
        }

        $builder = new SyntaxTreeBuilder($utf, ($modifiers&RegularExpression::PCRE_NO_AUTO_CAPTURE) !== 0);

        return new self($regularExpression, $builder->build($root));
    }

    /**
     * The pattern written back from the tree, with the delimiters and modifiers of the original.
     *
     * @throws RegularExpressionException
     */
    public function toRegularExpression(): RegularExpression
    {
        return new RegularExpression(
            $this->regularExpression->openDelimiter,
            (string) $this->tree,
            $this->regularExpression->closeDelimiter,
            $this->regularExpression->modifiers,
        );
    }

    /**
     * A random string the whole pattern matches; see StringGenerator for how and its limits.
     *
     *     $info->generate(minLength: 8, maxLength: 12);
     *
     * @param int<0, max>|null $minLength the fewest characters (code points in UTF mode, bytes otherwise)
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no such string was found
     */
    public function generate(StringGenerator|null $generator = null, int|null $minLength = null, int|null $maxLength = null): string
    {
        return ($generator ?? new StringGenerator())->generate($this, $minLength, $maxLength);
    }

    /**
     * A random string the whole pattern does not match, most often one that misses it only just.
     *
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException no such string was found
     */
    public function generateNonMatching(StringGenerator|null $generator = null, int|null $minLength = null, int|null $maxLength = null): string
    {
        return ($generator ?? new StringGenerator())->generateNonMatching($this, $minLength, $maxLength);
    }

    /**
     * Different random strings, all matching the whole pattern, or with $matching false all not.
     *
     *     $info->generateMany(10, minLength: 4);
     *
     * @param int $count how many, at least one
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @return non-empty-list<string>
     *
     * @throws RegularExpressionException fewer were found
     */
    public function generateMany(
        int $count,
        StringGenerator|null $generator = null,
        int|null $minLength = null,
        int|null $maxLength = null,
        bool $matching = true,
    ): array {
        return ($generator ?? new StringGenerator())->generateMany($this, $count, $minLength, $maxLength, $matching);
    }

    /**
     * The capturing groups: number => name, or null for a group without a name.
     *
     * @return array<int, string|null>
     */
    public function getGroups(): array
    {
        return $this->tree->groups;
    }

    /**
     * @return int<0, max>
     */
    public function getMinLength(): int
    {
        return $this->tree->getMinLength();
    }

    /**
     * @return int<0, max>|null null when there is no limit or it is not known
     */
    public function getMaxLength(): int|null
    {
        return $this->tree->getMaxLength();
    }
}
