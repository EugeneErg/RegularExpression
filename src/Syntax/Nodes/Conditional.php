<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

use EugeneErg\RegularExpression\Syntax\Names;

use function count;
use function is_int;

/**
 * (?(condition)yes|no).
 *
 * The condition is a group reference (a number or a name), a recursion check ("R", "R1",
 * "R&name"), "DEFINE", a version check ("VERSION>=10.4"), or an assertion group, perhaps after
 * a callout.
 */
final readonly class Conditional implements SyntaxNode
{
    public function __construct(
        public int|string|Group $condition,
        public Alternation $body,
        public Callout|null $callout = null,
    ) {
    }

    public function __toString(): string
    {
        $condition = match (true) {
            $this->condition instanceof Group => ($this->callout ?? '') . $this->condition,
            is_int($this->condition) => '(' . $this->condition . ')',
            // a group named Rate is (<Rate>): (Rate) would be read as a check of recursion
            default => Names::isCheck($this->condition)
                ? '(' . $this->condition . ')'
                : '(<' . $this->condition . '>)',
        };

        return '(?' . $condition . $this->body . ')';
    }

    public function getMinLength(): int
    {
        if ($this->condition === 'DEFINE') {
            return 0;
        }

        return count($this->body->branches) === 1 ? 0 : $this->body->getMinLength();
    }

    public function getMaxLength(): int|null
    {
        return $this->condition === 'DEFINE' ? 0 : $this->body->getMaxLength();
    }
}
