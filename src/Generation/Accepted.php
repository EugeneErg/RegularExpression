<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Generation;

use Exception;

/**
 * (*ACCEPT) was reached: the subroutine call, or the whole match, ends here. On the way out every
 * part puts the text it made before the verb in front, so the catcher gets all that was made.
 *
 * @internal
 */
final class Accepted extends Exception
{
    public function __construct(public string $text = '')
    {
        parent::__construct();
    }
}
