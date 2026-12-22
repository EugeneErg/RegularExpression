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
 *     Text, the exception ← Syntax ← the core (RegularExpression, MatchResult …)
 *         ← Generation, Explain, Pcre ← ReDoS ← Lint ← Optimize
 *         ← Integration, Faker, Rector ← PHPStan, Psalm, Cli
 *
 * A module uses its own classes and those of lower layers only: the core knows no tool, a tool knows
 * the core and the tools below it.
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
        'InvalidPatternException' => 0,
        'Syntax' => 1,
        'RegularExpression' => 2,
        'RegularExpressions' => 2,
        'MatchResult' => 2,
        'Capture' => 2,
        'Generation' => 3,
        'Explain' => 3,
        'Pcre' => 3,
        'Ecma262' => 3,
        'Automata' => 4,
        'Diagram' => 4,
        'Format' => 4,
        'ReDoS' => 4,
        'Lint' => 5,
        'Transpile' => 5,
        'Guard' => 5,
        'Symfony' => 6,
        'Laravel' => 6,
        'Optimize' => 6,
        'Integration' => 7,
        'Faker' => 7,
        'Rector' => 7,
        'PHPStan' => 8,
        'Psalm' => 8,
        'Cli' => 8,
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
        $this->assertSame([], array_keys($found), 'a dependency against the layers');
    }
}
