<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression;

use Exception;
use Throwable;

class RegularExpressionException extends Exception
{
    public function __construct(
        string|null $message = null,
        int|null $code = null,
        string|null $file = null,
        int|null $line = null,
        Throwable|null $previous = null,
    ) {
        parent::__construct($message ?? preg_last_error_msg(), $code ?? preg_last_error(), $previous);

        if ($file !== null) {
            $this->file = $file;
        }

        if ($line !== null) {
            $this->line = $line;
        }
    }
}
