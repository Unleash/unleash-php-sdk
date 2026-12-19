<?php

namespace Unleash\Client\ConstraintValidator;

use Override;
use TypeError;
use Unleash\Client\Configuration\Context;
use Unleash\Client\ConstraintValidator\Operator\Date\DateAfterOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Date\DateBeforeOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Lists\InListOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Lists\NotInListOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Number\NumberEqualsOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Number\NumberGreaterThanOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Number\NumberGreaterThanOrEqualsOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Number\NumberLowerThanOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Number\NumberLowerThanOrEqualsOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\String\StringContainsOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\String\StringEndsWithOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\String\StringStartsWithOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Version\VersionEqualsOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Version\VersionGreaterThanOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Version\VersionGreaterThanOrEqualsOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Version\VersionLowerThanOperatorValidator;
use Unleash\Client\ConstraintValidator\Operator\Version\VersionLowerThanOrEqualsOperatorValidator;
use Unleash\Client\DTO\Constraint;
use Unleash\Client\Enum\ConstraintOperator;
use Unleash\Client\Exception\OperatorValidatorException;

final class DefaultConstraintValidator implements ConstraintValidator
{
    #[Override]
    public function validateConstraint(Constraint $constraint, Context $context): bool
    {
        $field = $constraint->getContextName();

        try {
            $currentValue = $context->findContextValue($field) ?? '';
        } catch (TypeError) {
            // The context holds a value that isn't a string, e.g. an array passed to the
            // UnleashContext constructor, and the lookup refuses to return it. Such a value
            // cannot satisfy any constraint and, just like a failing validator, it must not be
            // inverted to true.
            return false;
        }

        $callback = $this->getValidationCallback($constraint->getOperator());
        $valueToPass = $constraint->getSingleValue() !== null
            ? $constraint->getSingleValue()
            : $constraint->getValues();

        $isCaseInsensitive = $constraint->isCaseInsensitive();
        if ($isCaseInsensitive) {
            $currentValue = $this->makeCaseInsensitive($currentValue);
            $valueToPass = $valueToPass === null ? null : $this->makeCaseInsensitive($valueToPass);
        }

        // Catch any possible validator exceptions to avoid inverting result that failed due to
        // wrong data being passed to true.
        try {
            $result = $callback($currentValue, $valueToPass);

            $isInverted = $constraint->isInverted();
            if ($isInverted) {
                $result = !$result;
            }
        } catch (OperatorValidatorException) {
            $result = false;
        }

        return (bool) $result;
    }

    /**
     * @template T of string|array<mixed>
     *
     * @param T $value
     *
     * @return T
     *
     * @noinspection PhpDocSignatureInspection
     */
    private function makeCaseInsensitive(string|array $value): string|array
    {
        if (is_string($value)) {
            // @phpstan-ignore-next-line return.type
            return mb_strtolower($value);
        }

        $result = [];
        foreach ($value as $key => $item) {
            assert(is_array($item) || is_string($item));
            $result[$key] = $this->makeCaseInsensitive($item);
        }

        // @phpstan-ignore-next-line return.type
        return $result;
    }

    private function getValidationCallback(string $operator): callable
    {
        return match ($operator) {
            // list
            ConstraintOperator::IN_LIST => new InListOperatorValidator(),
            ConstraintOperator::NOT_IN_LIST => new NotInListOperatorValidator(),
            // strings
            ConstraintOperator::STRING_STARTS_WITH => new StringStartsWithOperatorValidator(),
            ConstraintOperator::STRING_ENDS_WITH => new StringEndsWithOperatorValidator(),
            ConstraintOperator::STRING_CONTAINS => new StringContainsOperatorValidator(),
            // numbers
            ConstraintOperator::NUMBER_EQUALS => new NumberEqualsOperatorValidator(),
            ConstraintOperator::NUMBER_GREATER_THAN => new NumberGreaterThanOperatorValidator(),
            ConstraintOperator::NUMBER_GREATER_THAN_OR_EQUALS => new NumberGreaterThanOrEqualsOperatorValidator(),
            ConstraintOperator::NUMBER_LOWER_THAN => new NumberLowerThanOperatorValidator(),
            ConstraintOperator::NUMBER_LOWER_THAN_OR_EQUALS => new NumberLowerThanOrEqualsOperatorValidator(),
            // date
            ConstraintOperator::DATE_AFTER => new DateAfterOperatorValidator(),
            ConstraintOperator::DATE_BEFORE => new DateBeforeOperatorValidator(),
            // version
            ConstraintOperator::VERSION_EQUALS => new VersionEqualsOperatorValidator(),
            ConstraintOperator::VERSION_GREATER_THAN => new VersionGreaterThanOperatorValidator(),
            ConstraintOperator::VERSION_LOWER_THAN => new VersionLowerThanOperatorValidator(),
            ConstraintOperator::VERSION_LOWER_THAN_OR_EQUALS => new VersionLowerThanOrEqualsOperatorValidator(),
            ConstraintOperator::VERSION_GREATER_THAN_OR_EQUALS => new VersionGreaterThanOrEqualsOperatorValidator(),

            default => fn () => false,
        };
    }
}
