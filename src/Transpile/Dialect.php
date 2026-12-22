<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Transpile;

/**
 * A language whose regular expressions a pattern can be written in.
 */
enum Dialect: string
{
    /**
     * RegExp, with the u flag.
     */
    case JavaScript = 'javascript';

    /**
     * the module re, on str.
     */
    case Python = 'python';

    /**
     * the package regexp.
     */
    case Go = 'go';

    /**
     * the crate regex.
     */
    case Rust = 'rust';
}
