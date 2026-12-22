<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Guard;

/**
 * Why a pattern is not taken, for the one who wrote it.
 */
final readonly class Rejection
{
    /**
     * @param Reason $reason stable, to decide on and to translate by
     * @param string $message for people, in English: may be reworded in any release
     * @param string|null $part the part of the pattern it is about, when it is about one
     */
    public function __construct(public Reason $reason, public string $message, public string|null $part = null)
    {
    }
}
