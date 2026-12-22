<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use EugeneErg\RegularExpression\Lint\Finding;

use function getcwd;
use function hash;
use function preg_replace;
use function str_starts_with;
use function strlen;
use function substr;

/**
 * What is said of one place of the code scanned.
 *
 * @internal
 */
final readonly class Report
{
    /**
     * @param string $kind "invalid", "redos" … or the linter's rule
     * @param string $severity Finding::ERROR, WARNING or INFO
     */
    public function __construct(public string $file, public int $line, public string $kind, public string $message, public string $severity)
    {
    }

    /**
     * The file from the directory the command is run in, as the services that show reports on lines take it.
     */
    public function path(): string
    {
        $path = (string) preg_replace('{^(?:\\./)++}', '', strtr($this->file, '\\', '/'));
        $here = rtrim(strtr((string) getcwd(), '\\', '/'), '/') . '/';

        return str_starts_with($path, $here) ? substr($path, strlen($here)) : $path;
    }

    /**
     * The same for the same finding when lines are added above it; the input a ReDoS is shown on differs from
     * run to run, and is left out.
     */
    public function fingerprint(): string
    {
        return hash('sha256', $this->path() . "\0" . $this->kind . "\0" . preg_replace('{ An input of .*+}s', '', $this->message));
    }

    public function fails(): bool
    {
        return $this->severity !== Finding::INFO;
    }
}
