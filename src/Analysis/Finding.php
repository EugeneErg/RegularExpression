<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Analysis;

/**
 * Something the linter found in a pattern.
 */
final readonly class Finding
{
    /**
     * the pattern does not do what it seems to: a multibyte character read as bytes.
     */
    public const ERROR = 'error';

    /**
     * most likely a mistake: a part that never matches, an anchor that binds one branch only.
     */
    public const WARNING = 'warning';

    /**
     * the same can be written shorter or plainer.
     */
    public const INFO = 'info';

    /**
     * @param string $rule its identifier, such as "anchor.alternation"
     * @param self::ERROR|self::INFO|self::WARNING $severity
     * @param string $message what is wrong, in plain English
     * @param string $part the part of the pattern it is about, as the syntax tree writes it
     * @param string|null $fix what to write instead of the part, when there is one fix
     */
    public function __construct(
        public string $rule,
        public string $severity,
        public string $message,
        public string $part,
        public string|null $fix = null,
    ) {
    }
}
