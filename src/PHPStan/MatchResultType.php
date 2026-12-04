<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\MatchResult;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * A MatchResult of a pattern PHPStan knows: which groups it can have, and which it always has.
 *
 * @internal
 */
final class MatchResultType extends ObjectType
{
    public function __construct(public readonly string $source)
    {
        parent::__construct(MatchResult::class);
    }

    public function equals(Type $type): bool
    {
        return $type instanceof self && $type->source === $this->source;
    }

    public function describe(VerbosityLevel $level): string
    {
        return parent::describe($level) . '<' . $this->source . '>';
    }
}
