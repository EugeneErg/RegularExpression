<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Laravel;

use Closure;
use EugeneErg\RegularExpression\Guard\PatternGuard;
use Illuminate\Contracts\Validation\ValidationRule;

use function is_string;

/**
 * A value that is a pattern the application can use, by the PatternGuard:
 *
 *     'filter' => ['required', new ValidPattern(new PatternGuard(delimited: false))],
 *
 * The message is the guard's, in English; with a translation of validation.pattern.{reason}, such as
 * validation.pattern.redos, give translated: true.
 */
final readonly class ValidPattern implements ValidationRule
{
    public function __construct(private PatternGuard $guard = new PatternGuard(), private bool $translated = false)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value)) {
            $fail('The :attribute field must be a string.');

            return;
        }

        $rejection = $this->guard->check($value);

        if ($rejection === null) {
            return;
        }

        if ($this->translated) {
            $fail('validation.pattern.' . $rejection->reason->value)->translate(['part' => (string) $rejection->part]);

            return;
        }

        $fail($rejection->message);
    }
}
