<?php

declare(strict_types=1);

namespace Tests\Rector;

use Iterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Rector\Testing\PHPUnit\AbstractRectorTestCase;

/**
 * @internal
 */
final class OptimizeRectorTest extends AbstractRectorTestCase
{
    #[Test]
    #[DataProvider('provideRewritesCases')]
    public function rewrites(string $file): void
    {
        $this->doTestFile($file);
    }

    /**
     * @return Iterator<array-key, array{string}>
     */
    public static function provideRewritesCases(): iterable
    {
        return self::yieldFilesFromDirectory(__DIR__ . '/Fixture/Optimize');
    }

    public function provideConfigFilePath(): string
    {
        return __DIR__ . '/config/optimize.php';
    }
}
