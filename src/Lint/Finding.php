<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Lint;

use EugeneErg\RegularExpression\Text\Utf8;

use function preg_match;
use function str_replace;
use function substr;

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
     * @param string $part the part of the pattern it is about, as it is written there; with line breaks or characters
     *                     that cannot be seen, as the syntax tree writes it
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

    /**
     * @internal the linter's: the rules know the part as the syntax tree writes it, [\ \t], and people as it is
     * in their code, [ \t]
     */
    public function asWrittenIn(string $pattern, bool $utf): self
    {
        if ($this->offset === null || $this->length === null) {
            return $this;
        }

        $before = $utf ? Utf8::substring($pattern, 0, $this->offset) : substr($pattern, 0, $this->offset);
        $written = $utf ? Utf8::substring($pattern, $this->offset, $this->length) : substr($pattern, $this->offset, $this->length);
        // \8 and then 0{8} for eight zeros would be \80{8}
        $joins = $this->fix !== null && preg_match('{^\\d}', $this->fix) === 1 && preg_match('{(?<!\\\\)(?:\\\\\\\\)*+\\\\\\d++$}D', $before) === 1;
        $fix = $joins ? null : $this->fix;
        $message = $this->message;

        // what cannot be read, or is not what it seems (é without the u modifier), is as the tree writes it: \x{200b}
        if ($this->part === '' || preg_match($utf ? '{^(?: |[^\\p{C}\\p{Z}])++$}Du' : '{^[ -~]++$}D', $written) !== 1) {
            $written = $this->part;
        } elseif ($written !== $this->part) {
            $message = str_replace($this->part, $written, $message);
            $fix = $fix === null ? null : str_replace($this->part, $written, $fix);
        }

        return new self($this->rule, $this->severity, $message, $written, $fix, $this->offset, $this->length);
    }
}
