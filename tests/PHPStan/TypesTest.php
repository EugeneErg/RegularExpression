<?php

declare(strict_types=1);

namespace Tests\PHPStan;

use PHPStan\Testing\TypeInferenceTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * @internal
 */
final class TypesTest extends TypeInferenceTestCase
{
    public static function getAdditionalConfigFiles(): array
    {
        return [__DIR__ . '/../../extension.neon'];
    }

    #[Test]
    #[DataProvider('provideTypesCases')]
    public function types(string $assertType, string $file, mixed ...$args): void
    {
        $this->assertFileAsserts($assertType, $file, ...$args);
    }

    /**
     * @return iterable<mixed>
     */
    public static function provideTypesCases(): iterable
    {
        yield from self::gatherAssertTypes(__DIR__ . '/data/types.php');
    }
}
