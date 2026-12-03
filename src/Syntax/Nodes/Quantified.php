<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

/**
 * A part repeated: a*, a+?, a{2,5}+.
 */
final readonly class Quantified implements SyntaxNode
{
    public const GREEDY = '';

    public const LAZY = '?';

    public const POSSESSIVE = '+';

    /**
     * @param int<0, max> $min
     * @param int<0, max>|null $max null: no limit
     * @param self::GREEDY|self::LAZY|self::POSSESSIVE $mode
     */
    public function __construct(
        public SyntaxNode $node,
        public int $min,
        public int|null $max,
        public string $mode = self::GREEDY,
    ) {
    }

    public function __toString(): string
    {
        $quantifier = match (true) {
            $this->min === 0 && $this->max === null => '*',
            $this->min === 1 && $this->max === null => '+',
            $this->min === 0 && $this->max === 1 => '?',
            $this->max === null => '{' . $this->min . ',}',
            $this->min === $this->max => '{' . $this->min . '}',
            default => '{' . $this->min . ',' . $this->max . '}',
        };

        return $this->node . $quantifier . $this->mode;
    }

    public function getMinLength(): int
    {
        return $this->min * $this->node->getMinLength();
    }

    public function getMaxLength(): int|null
    {
        $length = $this->node->getMaxLength();

        if ($length === 0 || $this->max === 0) {
            return 0;
        }

        return $length === null || $this->max === null ? null : $length * $this->max;
    }
}
