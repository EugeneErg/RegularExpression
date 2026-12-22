<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Guard;

/**
 * Why a pattern is not taken: stable codes to decide on. A minor release may add cases.
 */
enum Reason: string
{
    /**
     * nothing is written.
     */
    case Blank = 'blank';

    case TooLong = 'too-long';

    /**
     * it is not UTF-8.
     */
    case Encoding = 'encoding';

    /**
     * PCRE does not compile it.
     */
    case Invalid = 'invalid';

    /**
     * a modifier that is not allowed.
     */
    case Modifier = 'modifier';

    /**
     * recursion, a verb, a callout, a start option or \C.
     */
    case Construct = 'construct';

    /**
     * PCRE gives up on an input that was found.
     */
    case ReDoS = 'redos';
}
