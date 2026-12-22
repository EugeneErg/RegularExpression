<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Transpile;

use EugeneErg\RegularExpression\Ecma262\Notation;

use function sprintf;

/**
 * Characters as Go and Rust both write them, and PCRE reads them alike: \x{…}, the general categories,
 * and no \d or \w, which are ASCII in Go and Unicode in Rust.
 *
 * @internal
 */
final class LinearNotation extends Notation
{
    protected const string SPECIAL = '\\^$.*+?()[]{}|';

    protected const string SPECIAL_IN_CLASS = '\\]^-[&~';

    public function __construct(private readonly Dialect|null $dialect)
    {
    }

    public function character(int $codePoint, bool $inClass): string
    {
        // Rust takes no surrogates, not at the end of a range either
        return parent::character(match ($codePoint) {
            0xD800 => 0xE000,
            0xDFFF => 0xD7FF,
            default => $codePoint,
        }, $inClass);
    }

    public function escapes(): array
    {
        return $this->dialect === Dialect::Go ? parent::escapes() : [];
    }

    public function members(): array|null
    {
        return null;
    }

    public function none(): string
    {
        return $this->dialect === null ? '(?!)' : '[^\\x00-\\x{10FFFF}]';
    }

    protected function escape(int $codePoint): string
    {
        return sprintf('\\x{%X}', $codePoint);
    }
}
