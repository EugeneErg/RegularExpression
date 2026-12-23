<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Symfony;

use Attribute;
use EugeneErg\RegularExpression\Guard\PatternGuard;
use Symfony\Component\Validator\Constraint;

/**
 * A value that is a pattern the application can use, by the PatternGuard with these settings:
 *
 *     #[ValidPattern(delimited: false)]
 *     public string $filter;
 *
 * An empty value is left to NotBlank, as with Symfony's own constraints.
 */
#[Attribute(Attribute::TARGET_PROPERTY|Attribute::TARGET_METHOD|Attribute::IS_REPEATABLE)]
final class ValidPattern extends Constraint
{
    /**
     * The code of the violation; its cause is the Rejection, with the reason.
     */
    public const string INVALID_PATTERN_ERROR = '9f1f3f0c-3f0e-4d5c-9b0b-6a1f0c1f7a51';

    protected const array ERROR_NAMES = [self::INVALID_PATTERN_ERROR => 'INVALID_PATTERN_ERROR'];

    /**
     * @param string|null $message instead of the reason; {{ reason }} in it is the reason, {{ code }} its code
     * @param list<string>|null $groups
     */
    public function __construct(
        public readonly bool $delimited = true,
        public readonly string $modifiers = 'imsxuD',
        public readonly int $maxLength = 500,
        public readonly bool $advanced = false,
        public readonly float $reDoSSeconds = 0.5,
        public readonly string|null $message = null,
        array|null $groups = null,
        mixed $payload = null,
        public readonly int $textLength = 1000,
    ) {
        parent::__construct(null, $groups, $payload);
    }

    public function guard(): PatternGuard
    {
        return new PatternGuard($this->delimited, $this->modifiers, $this->maxLength, $this->advanced, $this->reDoSSeconds, textLength: $this->textLength);
    }
}
