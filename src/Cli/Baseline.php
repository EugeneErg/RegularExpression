<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use InvalidArgumentException;
use JsonException;

use function file_get_contents;
use function file_put_contents;
use function is_array;
use function is_file;
use function is_int;
use function json_decode;
use function json_encode;
use function sprintf;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * The findings a project has already, kept in a file: only new ones are reported.
 *
 * @internal
 */
final class Baseline
{
    /**
     * @param array<string, array<string, int>> $known how often each finding is in each file, by fingerprint
     */
    private function __construct(private array $known)
    {
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function read(string $file): self
    {
        if (!is_file($file)) {
            throw new InvalidArgumentException(sprintf('there is no baseline %s: write it with --write-baseline=%1$s.', $file));
        }

        try {
            $files = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $files = null;
        }

        $known = [];

        foreach (is_array($files) ? $files : throw new InvalidArgumentException(sprintf('%s is no baseline.', $file)) as $path => $findings) {
            foreach (is_array($findings) ? $findings : [] as $fingerprint => $count) {
                if (is_int($count)) {
                    $known[(string) $path][(string) $fingerprint] = $count;
                }
            }
        }

        return new self($known);
    }

    /**
     * @param list<Report> $reports
     */
    public static function write(string $file, array $reports): bool
    {
        $known = [];

        foreach ($reports as $report) {
            $key = self::key($report);
            $known[$report->path()][$key] = ($known[$report->path()][$key] ?? 0) + 1;
        }

        return @file_put_contents($file, json_encode((object) $known, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n") !== false;
    }

    /**
     * The rule is kept in sight, to see in a diff what goes and what comes.
     */
    private static function key(Report $report): string
    {
        return $report->kind . ' ' . substr($report->fingerprint(), 0, 16);
    }

    /**
     * Whether the finding is one of those known; each is known as often as it was there.
     */
    public function knows(Report $report): bool
    {
        $count = $this->known[$report->path()][self::key($report)] ?? 0;

        if ($count === 0) {
            return false;
        }

        $this->known[$report->path()][self::key($report)] = $count - 1;

        return true;
    }
}
