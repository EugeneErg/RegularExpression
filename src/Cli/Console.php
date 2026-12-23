<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

use function fwrite;
use function ini_set;
use function stream_get_contents;

use const PHP_EOL;

/**
 * Where a command reads and writes.
 *
 * @internal
 */
final readonly class Console
{
    /**
     * @param resource $input
     * @param resource $output
     * @param resource $errors
     */
    public function __construct(public mixed $input, public mixed $output, private mixed $errors)
    {
    }

    /**
     * @return int 0, the exit code of a command that has only this to say
     */
    public function write(string $line): int
    {
        fwrite($this->output, $line . PHP_EOL);

        return 0;
    }

    public function error(string $line): void
    {
        fwrite($this->errors, $line . PHP_EOL);
    }

    public function read(): string
    {
        return (string) stream_get_contents($this->input);
    }

    /**
     * For a server: a warning written to the output would break the protocol.
     */
    public function keepWarningsApart(): void
    {
        ini_set('display_errors', 'stderr');
    }
}
