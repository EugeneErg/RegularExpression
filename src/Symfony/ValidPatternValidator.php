<?php

declare(strict_types=1);

namespace EugeneErg\RegularExpression\Symfony;

use Stringable;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

use function is_string;

final class ValidPatternValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof ValidPattern) {
            throw new UnexpectedTypeException($constraint, ValidPattern::class);
        }

        if ($value === null || $value === '') {
            return;
        }

        if (!is_string($value) && !$value instanceof Stringable) {
            throw new UnexpectedValueException($value, 'string');
        }

        $rejection = $constraint->guard()->check((string) $value);

        if ($rejection !== null) {
            $this->context->buildViolation($constraint->message ?? $rejection->message)
                ->setParameter('{{ reason }}', $rejection->message)
                ->setParameter('{{ code }}', $rejection->reason->value)
                ->setInvalidValue($value)
                ->setCode(ValidPattern::INVALID_PATTERN_ERROR)
                ->setCause($rejection)
                ->addViolation();
        }
    }
}
