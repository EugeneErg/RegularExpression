<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Cli;

/**
 * What every command says of itself: a Command is given the arguments as they are, a PatternCommand one
 * pattern already read.
 *
 * @internal
 */
interface Described
{
    public function name(): string;

    /**
     * For the help: what it does, and its options.
     */
    public function description(): string;

    /**
     * The names of its options, without --.
     *
     * @return list<string>
     */
    public function options(): array;
}
