<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

use EugeneErg\RegularExpression\Text\Utf8;

use function chr;
use function sprintf;

/**
 * One character.
 */
final readonly class Literal implements ClassItem, SyntaxNode
{
    private const SPECIAL = '\\^$.[|()?*+{} #';

    private const CLASS_SPECIAL = '\\]-[^ ';

    private const NAMED = ["\t" => '\\t', "\n" => '\\n', "\r" => '\\r', "\f" => '\\f', "\e" => '\\e'];

    /**
     * @param int<0, max> $codePoint the character's code (a byte when $utf is false)
     * @param bool $utf whether the pattern is read as UTF-8
     */
    public function __construct(public int $codePoint, public bool $utf = false)
    {
    }

    public function __toString(): string
    {
        return $this->write(self::SPECIAL);
    }

    public function toClassString(): string
    {
        return $this->write(self::CLASS_SPECIAL);
    }

    /**
     * The character itself: UTF-8 when the pattern is, a byte otherwise.
     */
    public function value(): string
    {
        return $this->utf ? Utf8::chr($this->codePoint) : chr($this->codePoint);
    }

    public function getMinLength(): int
    {
        return 1;
    }

    public function getMaxLength(): int
    {
        return 1;
    }

    private function write(string $special): string
    {
        if ($this->codePoint < 0x80) {
            $char = chr($this->codePoint);

            if (str_contains($special, $char)) {
                return '\\' . $char;
            }

            if ($this->codePoint < 0x20 || $this->codePoint === 0x7F) {
                return self::NAMED[$char] ?? sprintf('\\x%02x', $this->codePoint);
            }

            return $char;
        }

        $value = $this->value();

        if (!$this->utf || preg_match('{^[\\p{C}\\p{Z}\\p{M}]$}u', $value) === 1) {
            return sprintf($this->codePoint > 0xFF ? '\\x{%x}' : '\\x%02x', $this->codePoint);
        }

        return $value;
    }
}
