<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Psalm;

use EugeneErg\RegularExpression\Integration\Checks;
use Psalm\Plugin\PluginEntryPointInterface;
use Psalm\PluginRegistrationSocket;
use SimpleXMLElement;

use function class_exists;
use function in_array;
use function is_numeric;
use function preg_split;
use function strtolower;
use function trim;

use const PREG_SPLIT_NO_EMPTY;

/**
 * The Psalm plugin: in psalm.xml,.
 *
 *     <plugins>
 *         <pluginClass class="EugeneErg\RegularExpression\Psalm\Plugin">
 *             <reDoSSeconds>1.0</reDoSSeconds>
 *         </pluginClass>
 *     </plugins>
 *
 * or vendor/bin/psalm-plugin enable eugene-erg/regular-expression. The settings, all optional, are
 * those of the PHPStan extension: reDoS, reDoSSeconds, lint, lintSimplifications, preg, frameworks, and
 * lintWithout, the codes to leave out, separated by commas or spaces:
 * <lintWithout>class.single, alternation.characters</lintWithout>; and php, the versions the project runs on,
 * to be told what of a pattern some of them refuse: <php>^8.1</php>; and calls, those of the
 * project's own that are given a pattern: <calls>App\Str::matches#1</calls>.
 */
final class Plugin implements PluginEntryPointInterface
{
    public function __invoke(PluginRegistrationSocket $registration, SimpleXMLElement|null $config = null): void
    {
        Hooks::$checks = new Checks(
            self::flag($config, 'lint', true),
            self::flag($config, 'lintSimplifications', false),
            self::flag($config, 'reDoS', true),
            self::number($config, 'reDoSSeconds', 1.0),
            self::codes($config, 'lintWithout'),
            self::setting($config, 'php'),
            self::codes($config, 'calls'),
        );
        Hooks::$preg = self::flag($config, 'preg', true);
        Hooks::$frameworks = self::flag($config, 'frameworks', true);

        // Psalm takes only classes already loaded
        foreach ([Hooks::class, ClassHooks::class, FunctionHooks::class, Types::class] as $hooks) {
            class_exists($hooks);
            $registration->registerHooksFromClass($hooks);
        }
    }

    private static function flag(SimpleXMLElement|null $config, string $name, bool $default): bool
    {
        $text = self::setting($config, $name);

        return $text === null ? $default : !in_array(strtolower($text), ['false', '0', 'no', 'off'], true);
    }

    private static function number(SimpleXMLElement|null $config, string $name, float $default): float
    {
        $text = self::setting($config, $name);

        return $text !== null && is_numeric($text) ? (float) $text : $default;
    }

    /**
     * @return list<string>
     */
    private static function codes(SimpleXMLElement|null $config, string $name): array
    {
        $split = preg_split('{[\\s,]+}', self::setting($config, $name) ?? '', -1, PREG_SPLIT_NO_EMPTY);

        return $split === false ? [] : $split;
    }

    private static function setting(SimpleXMLElement|null $config, string $name): string|null
    {
        foreach ($config?->children() ?? [] as $child) {
            if ($child->getName() === $name) {
                return trim((string) $child);
            }
        }

        return null;
    }
}
