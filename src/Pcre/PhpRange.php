<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Pcre;

use InvalidArgumentException;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function sprintf;
use function trim;
use function version_compare;

/**
 * The PHP versions a project runs on, written as in composer.json: ">=8.1", "^8.2", "8.1 - 8.4",
 * "~8.3.0 || 8.5.*". Each minor version is one: 8.2 is in ">=8.2.10", as its later releases are.
 */
final readonly class PhpRange
{
    /**
     * the PCRE2 each PHP brings (ext/pcre/pcre2lib of its branch). One built with the library of the
     * system, as Linux distributions do, has that one.
     */
    public const PCRE = [
        '7.3' => '10.32',
        '7.4' => '10.35',
        '8.0' => '10.35',
        '8.1' => '10.39',
        '8.2' => '10.40',
        '8.3' => '10.42',
        '8.4' => '10.44',
        '8.5' => '10.44',
    ];

    /**
     * @param non-empty-list<string> $versions of PCRE's keys, the oldest first
     */
    private function __construct(public string $constraint, public array $versions)
    {
    }

    /**
     * @throws InvalidArgumentException it is no constraint, or no PHP from 7.3 on is in it
     */
    public static function of(string $constraint): self
    {
        $versions = array_values(array_filter(
            array_map(strval(...), array_keys(self::PCRE)),
            static fn (string $version): bool => array_filter(
                (array) preg_split('{\\s*\\|\\|?\\s*}', trim($constraint)),
                static fn (mixed $part): bool => self::allows((string) $part, $version, $constraint),
            ) !== [],
        ));

        return $versions === []
            ? throw new InvalidArgumentException(sprintf('No PHP version from 7.3 to %s is in "%s".', array_key_last(self::PCRE), $constraint))
            : new self($constraint, $versions);
    }

    /**
     * The versions of a list in words: "8.1", "8.1 and 8.2", "8.1 to 8.3".
     *
     * @param list<string> $versions
     */
    public static function words(array $versions): string
    {
        $last = $versions[count($versions) - 1] ?? '';

        return match (count($versions)) {
            0, 1 => $last,
            2 => $versions[0] . ' and ' . $last,
            default => $versions[0] . ' to ' . $last,
        };
    }

    /**
     * Whether some release of a minor version, 8.2.0 to 8.2.99, is in all the parts between spaces.
     */
    private static function allows(string $all, string $version, string $constraint): bool
    {
        $all = (string) preg_replace(['{^\\s*([\\d.]+)\\s+-\\s+([\\d.]+)\\s*$}', '{(?<=[<>=!~^])\\s+}'], ['>=$1 <=$2', ''], $all);

        if (preg_match_all('{[^\\s,]+}', $all, $parts) < 1) {
            throw self::unreadable($constraint);
        }

        foreach ($parts[0] as $part) {
            if ($part !== '*' && !self::meets($part, $version, $constraint)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether some release of a minor version is in one part: >=8.1, ^8.2, 8.3.*.
     */
    private static function meets(string $part, string $version, string $constraint): bool
    {
        if (preg_match('{^(>=|<=|>|<|!=|==?|\\^|~)?v?(\\d+)(?:\\.(\\d+|[*x]))?(?:\\.(\\d+|[*x]))?(?:\\.\\d+)?(?:[-@]\\w+)?$}D', $part, $found) !== 1) {
            throw self::unreadable($constraint);
        }

        [, $operator, $major] = $found;
        $minor = isset($found[3]) && ctype_digit($found[3]) ? $found[3] : null;
        $patch = isset($found[4]) && ctype_digit($found[4]) ? $found[4] : null;
        $from = $major . '.' . ($minor ?? '0') . '.' . ($patch ?? '0');
        $first = $version . '.0';
        $last = $version . '.99';
        $inMajor = str_starts_with($version, $major . '.');
        $inMinor = $minor === null ? $inMajor : $version === $major . '.' . $minor;

        return match ($operator) {
            '>=' => version_compare($last, $from, '>='),
            '>' => version_compare($last, $from, '>'),
            // <8.4 is up to 8.3, <=8.4 takes 8.4.0 only, which is one of 8.4
            '<' => version_compare($first, $from, '<'),
            '<=' => version_compare($first, $from, '<='),
            // one release left out leaves the others
            '!=' => $patch !== null || !$inMinor,
            '^' => $inMajor && version_compare($last, $from, '>='),
            '~' => $patch !== null ? $inMinor : $inMajor && version_compare($last, $from, '>='),
            default => $inMinor,
        };
    }

    private static function unreadable(string $constraint): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('"%s" is not a constraint on versions of PHP.', $constraint));
    }

    private static function pcre(string $version): string
    {
        return array_key_exists($version, self::PCRE) ? self::PCRE[$version] : '10.0';
    }

    /**
     * The versions whose own PCRE2 is older than a release.
     *
     * @return list<string>
     */
    public function before(string $pcre): array
    {
        return array_values(array_filter($this->versions, static fn (string $version): bool => version_compare(self::pcre($version), $pcre, '<')));
    }

    /**
     * The versions of the range older than a version of PHP.
     *
     * @return list<string>
     */
    public function beforePhp(string $php): array
    {
        return array_values(array_filter($this->versions, static fn (string $version): bool => version_compare($version, $php, '<')));
    }

    /**
     * Whether some versions of the range have a PCRE2 older than a release and some have not.
     */
    public function crosses(string $pcre): bool
    {
        $before = count($this->before($pcre));

        return $before > 0 && $before < count($this->versions);
    }
}
