<?php

declare(strict_types=1);

namespace Presentation\Validation;

use BackedEnum;
use ReflectionEnum;
use ReflectionEnumBackedCase;
use ValueError;
use Watch\Domain\ValueObjects\WatchFeedbackType;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

/**
 * Converts already-validated HTTP values into Watch enums without making
 * request handlers responsible for domain object construction.
 */
final class WatchRequestValues
{
    public function mode(string $value): WatchMode
    {
        $enum = $this->fromBackingValue(
            'Watch\Domain\ValueObjects\WatchMode',
            $value,
        );

        if (!$enum instanceof WatchMode) {
            throw $this->invalidValue($value, 'watch mode');
        }

        return $enum;
    }

    public function feedbackType(string $value): WatchFeedbackType
    {
        $enum = $this->fromBackingValue(
            'Watch\Domain\ValueObjects\WatchFeedbackType',
            $value,
        );

        if (!$enum instanceof WatchFeedbackType) {
            throw $this->invalidValue($value, 'watch feedback type');
        }

        return $enum;
    }

    public function signalDisposition(string $value): WatchSignalDisposition
    {
        $enum = $this->fromBackingValue(
            'Watch\Domain\ValueObjects\WatchSignalDisposition',
            $value,
        );

        if (!$enum instanceof WatchSignalDisposition) {
            throw $this->invalidValue($value, 'watch signal disposition');
        }

        return $enum;
    }

    /**
     * @param class-string<BackedEnum> $enumClass
     */
    private function fromBackingValue(
        string $enumClass,
        string $value,
    ): BackedEnum {
        foreach ((new ReflectionEnum($enumClass))->getCases() as $case) {
            if (!$case instanceof ReflectionEnumBackedCase) {
                continue;
            }

            $enum = $case->getValue();
            if ($case->getBackingValue() === $value && $enum instanceof BackedEnum) {
                return $enum;
            }
        }

        throw $this->invalidValue($value, $enumClass);
    }

    private function invalidValue(string $value, string $type): ValueError
    {
        return new ValueError(sprintf('Invalid %s value <%s>.', $type, $value));
    }
}
