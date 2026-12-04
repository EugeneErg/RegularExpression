<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Faker;

use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;
use Faker\Provider\Base;
use Random\Engine\Mt19937;
use Random\Randomizer;

use const PHP_INT_MAX;

/**
 * Faker formatters for strings from PCRE patterns, with the whole syntax regexify() lacks:
 *
 *     $faker->addProvider(new RegularExpressionProvider($faker));
 *
 *     $faker->regex('/[A-Z]{3}-\d{4}/');                 // "GEE-0403"
 *     $faker->regex('/\w+/', minLength: 12, maxLength: 12);
 *     $faker->regexNot('/[A-Z]{3}-\d{4}/');              // "GEE-04O3": a near miss
 *     $faker->unique()->regex('/[a-z]{3}/');
 *
 * $faker->seed() makes them repeat: each string takes its seed from Faker's random numbers.
 */
final class RegularExpressionProvider extends Base
{
    /**
     * @var array<string, RegularExpression> the patterns read so far
     */
    private array $patterns = [];

    /**
     * A string the whole pattern matches.
     *
     * @param string $pattern with delimiters, as preg_* take it
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException
     */
    public function regex(string $pattern, int|null $minLength = null, int|null $maxLength = null): string
    {
        return $this->pattern($pattern)->generate($minLength, $maxLength, $this->generator());
    }

    /**
     * A string the whole pattern does not match, most often a matching one changed a little.
     *
     * @param string $pattern with delimiters, as preg_* take it
     * @param int<0, max>|null $minLength the fewest characters
     * @param int<0, max>|null $maxLength the most characters
     *
     * @throws RegularExpressionException
     */
    public function regexNot(string $pattern, int|null $minLength = null, int|null $maxLength = null): string
    {
        return $this->pattern($pattern)->generateNonMatching($minLength, $maxLength, $this->generator());
    }

    /**
     * @throws RegularExpressionException
     */
    private function pattern(string $pattern): RegularExpression
    {
        return $this->patterns[$pattern] ??= RegularExpression::fromPattern($pattern);
    }

    private function generator(): StringGenerator
    {
        return new StringGenerator(randomizer: new Randomizer(new Mt19937(self::numberBetween(0, PHP_INT_MAX))));
    }
}
