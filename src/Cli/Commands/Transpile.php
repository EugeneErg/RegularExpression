<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli\Commands;

use EugeneErg\RegularExpression\Cli\Console;
use EugeneErg\RegularExpression\Cli\Options;
use EugeneErg\RegularExpression\Cli\PatternCommand;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\Transpile\Dialect;
use EugeneErg\RegularExpression\Transpile\Transpiler;

use function implode;

/**
 * regex transpile: a pattern for another language.
 *
 * @internal
 */
final class Transpile implements PatternCommand
{
    public function name(): string
    {
        return 'transpile';
    }

    public function description(): string
    {
        return 'the pattern for another language: --to=javascript, python, go or rust; --code for the expression that compiles it';
    }

    public function options(): array
    {
        return ['to', 'code'];
    }

    public function run(RegularExpression $regex, Options $options, Console $console): int
    {
        $dialect = Dialect::tryFrom($options->text('to') ?? '');

        if ($dialect === null) {
            $console->error('regex transpile: say the language with --to=' . implode(', ', array_column(Dialect::cases(), 'value')) . '.');

            return 2;
        }

        try {
            $transpilation = (new Transpiler())->transpile($regex, $dialect);
        } catch (UntranslatableException $exception) {
            $console->error($exception->getMessage());

            return 1;
        }

        foreach ($transpilation->notes as $note) {
            $console->error($note);
        }

        return $console->write($options->has('code') ? $transpilation->code : $transpilation->pattern);
    }
}
