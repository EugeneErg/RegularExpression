<?php

declare(strict_types=1);

namespace Tests;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

use function array_keys;
use function explode;
use function file_get_contents;
use function ksort;
use function preg_match_all;
use function sprintf;
use function str_replace;
use function strlen;
use function substr;

/**
 * The dependencies of src/ go one way, from the integrations down to Text:
 *
 *     Text, the exception ← Syntax ← the core (RegularExpression, MatchResult …) ← Generation ← Lint ← Analysis ← Optimize
 *         ← Integration, Faker, Rector ← PHPStan, Psalm, Cli
 *
 * A module uses its own classes and those of lower layers only. The edges the 3.0 work (#31) still
 * has to remove are listed below; one that is gone must leave the list too.
 *
 * @internal
 */
final class ArchitectureTest extends TestCase
{
    private const SOURCE = __DIR__ . '/../src/';

    private const PREFIX = 'EugeneErg\\RegularExpression\\';

    /**
     * the layer of each module: the first part of a class name after the prefix.
     */
    private const LAYERS = [
        'Text' => 0,
        'RegularExpressionException' => 0,
        'Syntax' => 1,
        'RegularExpression' => 2,
        'RegularExpressions' => 2,
        'MatchResult' => 2,
        'Capture' => 2,
        'Generation' => 3,
        'Lint' => 4,
        'Analysis' => 5,
        'Optimize' => 6,
        'Integration' => 7,
        'Faker' => 7,
        'Rector' => 7,
        'PHPStan' => 8,
        'Psalm' => 8,
        'Cli' => 8,
    ];

    /**
     * the edges against the layers that are still there, by file, and the step of #31 that removes them.
     */
    private const KNOWN = [
        'RegularExpression.php → Analysis' => 'step 5: the tools leave the core',
        'RegularExpression.php → Generation' => 'step 5: the tools leave the core',
        'RegularExpression.php → Lint' => 'step 5: the tools leave the core',
        'RegularExpression.php → Optimize' => 'step 5: the tools leave the core',
        'Syntax/VersionRequirements.php → RegularExpression' => 'step 5: a tool, it moves out of Syntax',
    ];

    /**
     * The edges against the layers: "file → module".
     *
     * @return array<string, true>
     */
    private static function violations(): array
    {
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::SOURCE));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', substr($file->getPathname(), strlen(self::SOURCE)));
            $module = explode('/', substr($path, 0, -4))[0];
            preg_match_all('/^use ' . preg_quote(self::PREFIX, '/') . '(\\w+)/m', (string) file_get_contents($file->getPathname()), $uses);

            foreach ($uses[1] as $used) {
                if ($used === $module) {
                    continue;
                }

                self::assertArrayHasKey($module, self::LAYERS, sprintf('%s is in a module with no layer', $path));
                self::assertArrayHasKey($used, self::LAYERS, sprintf('%s uses %s, which has no layer', $path, $used));

                if (self::LAYERS[$used] >= self::LAYERS[$module]) {
                    $found[$path . ' → ' . $used] = true;
                }
            }
        }

        ksort($found);

        return $found;
    }

    #[Test]
    public function dependenciesGoDownTheLayers(): void
    {
        $found = self::violations();
        $known = self::KNOWN;
        ksort($known);

        $this->assertSame(array_keys($known), array_keys($found), 'a new edge against the layers, or a known one gone: update KNOWN');
    }
}
