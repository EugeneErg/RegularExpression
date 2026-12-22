<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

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
     * @param int|null $offset where the part is in the pattern without its delimiters, in code points (bytes of
     *                         a pattern that is not UTF-8); null when it is about more than one place, or a modifier
     * @param int|null $length its length there, as it was written
     */
    public function __construct(
        public string $rule,
        public string $severity,
        public string $message,
        public string $part,
        public string|null $fix = null,
        public int|null $offset = null,
        public int|null $length = null,
    ) {
    }
}
