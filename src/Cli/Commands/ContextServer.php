<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Command;
use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Mcp\Server;
use EugeneErg\RegularExpression\Cli\Options;

/**
 * regex mcp: the server for coding agents, Model Context Protocol.
 *
 * @internal
 */
final class ContextServer implements Command
{
    public function name(): string
    {
        return 'mcp';
    }

    public function description(): string
    {
        return 'a server for coding agents (Model Context Protocol): check, run, compare, explain and write patterns';
    }

    public function options(): array
    {
        return [];
    }

    public function run(array $arguments, Options $options, Console $console): int
    {
        $console->keepWarningsApart();

        return (new Server($console->input, $console->output))->run();
    }
}
