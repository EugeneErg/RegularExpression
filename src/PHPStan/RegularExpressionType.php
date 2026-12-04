<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\PHPStan;

use EugeneErg\RegularExpression\RegularExpression;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\VerbosityLevel;

/**
 * A RegularExpression whose pattern PHPStan knows.
 *
 * @internal
 */
final class RegularExpressionType extends ObjectType
{
    /**
     * @param string $source the pattern as preg_* take it: "/(?<year>\d{4})/"
     */
    public function __construct(public readonly string $source)
    {
        parent::__construct(RegularExpression::class);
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
