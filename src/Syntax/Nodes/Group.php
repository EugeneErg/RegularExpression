<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Syntax\Nodes;

use function in_array;

/**
 * A group: capturing (numbered, perhaps named), non-capturing with options, atomic, a branch
 * reset, a script run or a lookaround assertion.
 */
final readonly class Group implements SyntaxNode
{
    public const CAPTURING = 'capturing';

    public const NON_CAPTURING = 'non-capturing';

    public const ATOMIC = 'atomic';

    public const BRANCH_RESET = 'branch reset';

    public const LOOKAHEAD = 'lookahead';

    public const NEGATIVE_LOOKAHEAD = 'negative lookahead';

    public const LOOKBEHIND = 'lookbehind';

    public const NEGATIVE_LOOKBEHIND = 'negative lookbehind';

    public const NON_ATOMIC_LOOKAHEAD = 'non-atomic lookahead';

    public const NON_ATOMIC_LOOKBEHIND = 'non-atomic lookbehind';

    public const SCRIPT_RUN = 'script run';

    public const ATOMIC_SCRIPT_RUN = 'atomic script run';

    /**
     * (*scs:(1)…), PCRE2 10.45: matches the pattern against what a group captured.
     */
    public const SCAN_SUBSTRING = 'scan substring';

    private const OPENINGS = [
        self::ATOMIC => '(?>',
        self::BRANCH_RESET => '(?|',
        self::LOOKAHEAD => '(?=',
        self::NEGATIVE_LOOKAHEAD => '(?!',
        self::LOOKBEHIND => '(?<=',
        self::NEGATIVE_LOOKBEHIND => '(?<!',
        self::NON_ATOMIC_LOOKAHEAD => '(?*',
        self::NON_ATOMIC_LOOKBEHIND => '(?<*',
        self::SCRIPT_RUN => '(*sr:',
        self::ATOMIC_SCRIPT_RUN => '(*asr:',
    ];

    /**
     * @param self::ATOMIC|self::ATOMIC_SCRIPT_RUN|self::BRANCH_RESET|self::CAPTURING|self::LOOKAHEAD|self::LOOKBEHIND|self::NEGATIVE_LOOKAHEAD|self::NEGATIVE_LOOKBEHIND|self::NON_ATOMIC_LOOKAHEAD|self::NON_ATOMIC_LOOKBEHIND|self::NON_CAPTURING|self::SCAN_SUBSTRING|self::SCRIPT_RUN $kind
     * @param int|null $number the number of a capturing group
     * @param string|null $name the name of a capturing group
     * @param string $on options switched on inside a non-capturing group: (?i:…)
     * @param string $off options switched off: (?-i:…)
     * @param bool $reset (?^…:…): the options are reset first
     * @param list<int|string> $groups the groups a scan substring looks at, numbers or names
     */
    public function __construct(
        public string $kind,
        public Alternation $body,
        public int|null $number = null,
        public string|null $name = null,
        public string $on = '',
        public string $off = '',
        public bool $reset = false,
        public array $groups = [],
    ) {
    }

    public function __toString(): string
    {
        $opening = match ($this->kind) {
            self::CAPTURING => $this->name === null ? '(' : '(?<' . $this->name . '>',
            self::NON_CAPTURING => '(?' . OptionSetting::flags($this->on, $this->off, $this->reset) . ':',
            self::SCAN_SUBSTRING => '(*scs:(' . Subroutine::groupList($this->groups) . ')',
            default => self::OPENINGS[$this->kind],
        };

        return $opening . $this->body . ')';
    }

    public function isAssertion(): bool
    {
        return in_array($this->kind, [
            self::LOOKAHEAD,
            self::NEGATIVE_LOOKAHEAD,
            self::LOOKBEHIND,
            self::NEGATIVE_LOOKBEHIND,
            self::NON_ATOMIC_LOOKAHEAD,
            self::NON_ATOMIC_LOOKBEHIND,
            self::SCAN_SUBSTRING,
        ], true);
    }

    public function getMinLength(): int
    {
        return $this->isAssertion() ? 0 : $this->body->getMinLength();
    }

    public function getMaxLength(): int|null
    {
        return $this->isAssertion() ? 0 : $this->body->getMaxLength();
    }
}
