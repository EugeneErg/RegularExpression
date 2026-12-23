<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Command;
use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Lsp\Server;
use EugeneErg\RegularExpression\Cli\Options;
use PhpParser\ParserFactory;

use function class_exists;

/**
 * regex lsp: the language server for editors.
 *
 * @internal
 */
final class LanguageServer implements Command
{
    public function name(): string
    {
        return 'lsp';
    }

    public function description(): string
    {
        return 'a language server for editors: findings as you write, a pattern in words, fixes';
    }

    public function options(): array
    {
        return [];
    }

    public function run(array $arguments, Options $options, Console $console): int
    {
        if (!class_exists(ParserFactory::class)) {
            $console->error('regex lsp reads PHP with nikic/php-parser 5: composer require --dev nikic/php-parser');

            return 2;
        }

        $console->keepWarningsApart();

        return (new Server($console->input, $console->output))->run();
    }
}
