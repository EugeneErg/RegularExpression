<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Lint\Finding;

use function array_keys;
use function array_map;
use function count;
use function explode;
use function htmlspecialchars;
use function implode;
use function json_encode;
use function ord;
use function preg_replace_callback;
use function rawurlencode;
use function sprintf;
use function strtr;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * How scan writes its report: for people, and for what shows it on the lines of the code.
 *
 * @internal
 */
enum ReportFormat: string
{
    case Text = 'text';
    case Json = 'json';

    /**
     * annotations of GitHub Actions.
     */
    case GitHub = 'github';

    /**
     * code scanning of GitHub, and other services that take SARIF 2.1.0.
     */
    case Sarif = 'sarif';

    /**
     * Code Quality of GitLab.
     */
    case GitLab = 'gitlab';

    case Checkstyle = 'checkstyle';
    case JUnit = 'junit';

    private const HELP = 'https://eugeneerg.github.io/docs/regex/analysing';

    /**
     * @param list<Report> $reports
     */
    private static function sarif(array $reports): string
    {
        $rules = [];

        foreach ($reports as $report) {
            $rules[$report->kind] ??= count($rules);
        }

        // the same finding twice in a file has fingerprints of its own
        $seen = [];

        return self::encode([
            '$schema' => 'https://json.schemastore.org/sarif-2.1.0.json',
            'version' => '2.1.0',
            'runs' => [[
                'tool' => ['driver' => [
                    'name' => 'regular-expression',
                    'informationUri' => self::HELP,
                    'rules' => array_map(static fn (string $kind): array => ['id' => $kind, 'shortDescription' => ['text' => 'Regular expression: ' . $kind], 'helpUri' => self::HELP], array_keys($rules)),
                ]],
                'results' => array_map(static function (Report $report) use ($rules, &$seen): array {
                    $fingerprint = $report->fingerprint();
                    $seen[$fingerprint] = ($seen[$fingerprint] ?? 0) + 1;

                    return [
                        'ruleId' => $report->kind,
                        'ruleIndex' => $rules[$report->kind],
                        'level' => match ($report->severity) {
                            Finding::ERROR => 'error',
                            Finding::WARNING => 'warning',
                            default => 'note',
                        },
                        'message' => ['text' => $report->message],
                        'locations' => [['physicalLocation' => [
                            'artifactLocation' => ['uri' => implode('/', array_map(rawurlencode(...), explode('/', $report->path())))],
                            'region' => ['startLine' => $report->line],
                        ]]],
                        'partialFingerprints' => ['regularExpression/v1' => $fingerprint . ':' . $seen[$fingerprint]],
                    ];
                }, $reports),
            ]],
        ]);
    }

    /**
     * @param list<Report> $reports
     */
    private static function gitLab(array $reports): string
    {
        $seen = [];

        return self::encode(array_map(static function (Report $report) use (&$seen): array {
            $fingerprint = $report->fingerprint();
            $seen[$fingerprint] = ($seen[$fingerprint] ?? 0) + 1;

            return [
                'description' => $report->message,
                'check_name' => 'regex.' . $report->kind,
                'fingerprint' => $seen[$fingerprint] === 1 ? $fingerprint : hash('sha256', $fingerprint . $seen[$fingerprint]),
                'severity' => match ($report->severity) {
                    Finding::ERROR => 'major',
                    Finding::WARNING => 'minor',
                    default => 'info',
                },
                'location' => ['path' => $report->path(), 'lines' => ['begin' => $report->line]],
            ];
        }, $reports));
    }

    /**
     * @param list<Report> $reports
     */
    private static function checkstyle(array $reports): string
    {
        $lines = ['<?xml version="1.0" encoding="UTF-8"?>', '<checkstyle version="3.0">'];

        foreach (self::byFile($reports) as $file => $found) {
            $lines[] = sprintf('  <file name="%s">', self::xml($file));

            foreach ($found as $report) {
                $lines[] = sprintf(
                    '    <error line="%d" severity="%s" message="%s" source="regex.%s"/>',
                    $report->line,
                    $report->severity,
                    self::xml($report->message),
                    self::xml($report->kind),
                );
            }

            $lines[] = '  </file>';
        }

        return implode("\n", [...$lines, '</checkstyle>']);
    }

    /**
     * @param list<Report> $reports
     */
    private static function jUnit(array $reports): string
    {
        $failures = count(array_filter($reports, static fn (Report $report): bool => $report->fails()));
        $lines = [
            '<?xml version="1.0" encoding="UTF-8"?>',
            sprintf('<testsuites name="regex scan" tests="%d" failures="%d" errors="0">', max(1, count($reports)), $failures),
        ];

        foreach (self::byFile($reports) as $file => $found) {
            $file = self::xml($file);
            $lines[] = sprintf('  <testsuite name="%s" tests="%d" failures="%d" errors="0">', $file, count($found), count(array_filter($found, static fn (Report $report): bool => $report->fails())));

            foreach ($found as $report) {
                $case = sprintf('    <testcase name="%s:%d %s" classname="regex.%s" file="%1$s" line="%2$d"', $file, $report->line, self::xml($report->kind), self::xml($report->kind));
                $lines[] = $report->fails()
                    ? sprintf('%s><failure type="%s" message="%s"/></testcase>', $case, $report->severity, self::xml($report->message))
                    : sprintf('%s><system-out>%s</system-out></testcase>', $case, self::xml($report->message));
            }

            $lines[] = '  </testsuite>';
        }

        if ($reports === []) {
            // no test at all is taken for a report gone wrong
            $lines[] = '  <testsuite name="regex scan" tests="1" failures="0" errors="0"><testcase name="nothing found" classname="regex"/></testsuite>';
        }

        return implode("\n", [...$lines, '</testsuites>']);
    }

    private static function gitHub(Report $report): string
    {
        return sprintf(
            '::%s file=%s,line=%d,title=%s::%s',
            match ($report->severity) {
                Finding::ERROR => 'error',
                Finding::WARNING => 'warning',
                default => 'notice',
            },
            self::annotation($report->path(), true),
            $report->line,
            self::annotation('regex ' . $report->kind, true),
            self::annotation($report->message, false),
        );
    }

    /**
     * @param list<Report> $reports
     *
     * @return array<string, list<Report>>
     */
    private static function byFile(array $reports): array
    {
        $files = [];

        foreach ($reports as $report) {
            $files[$report->path()][] = $report;
        }

        return $files;
    }

    /**
     * A GitHub Actions workflow command's value: %, line breaks and, in a property, : and , escaped.
     */
    private static function annotation(string $value, bool $property): string
    {
        $value = strtr($value, ['%' => '%25', "\r" => '%0D', "\n" => '%0A']);

        return $property ? strtr($value, [':' => '%3A', ',' => '%2C']) : $value;
    }

    private static function xml(string $text): string
    {
        // characters XML has no way to write
        $text = (string) preg_replace_callback('{[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]}', static fn (array $char): string => sprintf('\\x%02X', ord($char[0])), $text);

        return strtr(htmlspecialchars($text, ENT_QUOTES|ENT_XML1|ENT_SUBSTITUTE, 'UTF-8'), ["\n" => '&#10;', "\r" => '&#13;', "\t" => '&#9;']);
    }

    /**
     * @param array<mixed> $value
     */
    private static function encode(array $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<Report> $reports
     * @param int $unread how many calls are given a pattern known only at run time
     *
     * @return list<string> the lines
     */
    public function write(array $reports, int $unread): array
    {
        return match ($this) {
            self::Json => [self::encode(array_map(static fn (Report $report): array => [
                'file' => $report->file, 'line' => $report->line, 'kind' => $report->kind, 'severity' => $report->severity, 'message' => $report->message,
            ], $reports))],
            self::GitHub => array_map(self::gitHub(...), $reports),
            self::Sarif => [self::sarif($reports)],
            self::GitLab => [self::gitLab($reports)],
            self::Checkstyle => [self::checkstyle($reports)],
            self::JUnit => [self::jUnit($reports)],
            self::Text => [
                ...array_map(static fn (Report $report): string => sprintf('%s:%d: %s [%s]', $report->file, $report->line, $report->message, $report->kind), $reports),
                ...$reports === [] ? ['nothing found'] : [],
                ...$unread === 0 ? [] : [sprintf('%d %s a pattern known only at run time, not checked; --unread lists them', $unread, $unread === 1 ? 'call is given' : 'calls are given')],
            ],
        };
    }
}
