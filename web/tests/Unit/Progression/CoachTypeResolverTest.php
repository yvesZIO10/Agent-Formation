<?php

declare(strict_types=1);

namespace Tests\Unit\Progression;

use PHPUnit\Framework\TestCase;
use Progression\Application\Services\CoachTypeResolver;
use Progression\Domain\ValueObjects\CoachType;
use Progression\Domain\ValueObjects\GoalType;

final class CoachTypeResolverTest extends TestCase
{
    public function testMapsGoalTypesToDedicatedCoaches(): void
    {
        $resolver = new CoachTypeResolver();

        self::assertSame(CoachType::ENGLISH, $resolver->resolve(GoalType::PROFESSIONAL_ENGLISH));
        self::assertSame(CoachType::SKILL, $resolver->resolve(GoalType::JOB_SKILLS));
        self::assertSame(CoachType::SALES, $resolver->resolve(GoalType::SALES));
        self::assertSame(CoachType::PROJECT, $resolver->resolve(GoalType::PROJECT_MANAGEMENT));
        self::assertSame(CoachType::PRODUCTIVITY, $resolver->resolve(GoalType::PRODUCTIVITY));
        self::assertSame(CoachType::CUSTOMER_SUCCESS, $resolver->resolve(GoalType::CUSTOMER_SUCCESS));
        self::assertSame(CoachType::STRATEGY, $resolver->resolve(GoalType::STRATEGY));
    }
}
