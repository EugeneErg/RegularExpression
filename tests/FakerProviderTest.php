<?php

declare(strict_types=1);

namespace Tests;

use EugeneErg\RegularExpression\Faker\RegularExpressionProvider;
use Faker\Factory;
use Faker\Generator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function strlen;

/**
 * @internal
 */
final class FakerProviderTest extends TestCase
{
    /**
     * The provider, added to a Faker generator seeded with $seed.
     *
     * @param-out Generator $generator
     */
    private static function faker(int $seed, Generator|null &$generator = null): RegularExpressionProvider
    {
        $generator = Factory::create();
        $provider = new RegularExpressionProvider($generator);
        $generator->addProvider($provider);
        $generator->seed($seed);

        return $provider;
    }

    #[Test]
    public function makesMatchingStrings(): void
    {
        $faker = self::faker(1);

        for ($i = 0; $i < 20; ++$i) {
            $this->assertMatchesRegularExpression('/^[A-Z]{3}-\\d{4}$/', $faker->regex('/[A-Z]{3}-\\d{4}/'));
        }
    }

    #[Test]
    public function handlesWhatRegexifyCannot(): void
    {
        $faker = self::faker(1);
        $string = $faker->regex('/(?<w>[a-z]+)=\\k<w>/');

        $this->assertMatchesRegularExpression('/^(?<w>[a-z]+)=\\k<w>$/', $string);
    }

    #[Test]
    public function aimsAtALength(): void
    {
        $this->assertSame(12, strlen(self::faker(1)->regex('/\\w+/', 12, 12)));
    }

    #[Test]
    public function makesNonMatchingStrings(): void
    {
        $faker = self::faker(1);

        for ($i = 0; $i < 20; ++$i) {
            $this->assertDoesNotMatchRegularExpression('/^[A-Z]{3}-\\d{4}$/', $faker->regexNot('/[A-Z]{3}-\\d{4}/'));
        }
    }

    #[Test]
    public function repeatsWithTheSameSeed(): void
    {
        // Faker's seed is PHP's global one: one generator after the other
        $first = self::faker(7);
        $strings = [$first->regex('/\\w{5,9}/'), $first->regexNot('/\\d+/')];
        $second = self::faker(7);

        $this->assertSame($strings, [$second->regex('/\\w{5,9}/'), $second->regexNot('/\\d+/')]);
        $this->assertNotSame(self::faker(7)->regex('/\\w{20}/'), self::faker(8)->regex('/\\w{20}/'));
    }

    #[Test]
    public function worksWithUnique(): void
    {
        self::faker(1, $faker);
        $strings = [];

        for ($i = 0; $i < 9; ++$i) {
            // a formatter of a provider is called through Generator::__call()
            $string = $faker->unique()->__call('regex', ['/[a-c]{2}/']);
            $this->assertIsString($string);
            $strings[] = $string;
        }

        sort($strings);
        $this->assertSame(['aa', 'ab', 'ac', 'ba', 'bb', 'bc', 'ca', 'cb', 'cc'], $strings);
    }
}
