<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\PlanSnapshotEntity;
use Doctrine\ORM\Mapping\Column;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use User\Domain\Entities\UserEntity;

/**
 * A getter must never write to a mapped field.
 *
 * `getPreferences()` and `getConfig()` used to cache their value object inside
 * the very property Doctrine had hydrated. Doctrine snapshots that property on
 * load, so the first read replaced an array with an object and every subsequent
 * change computation reported a difference. Consequences, in order of severity:
 *
 *  - UserEntity is versioned, so every authenticated request bumped
 *    `lock_version`. Two parallel requests then raced for the same version and
 *    the loser's UPDATE matched no row — OptimisticLockException, which the
 *    response finalizer turned into an empty 500 on a page that had rendered
 *    perfectly. That is what produced the six 500s on /app/* page loads.
 *  - Every request rewrote `plan.updated_at`, leaving the column meaningless.
 *  - Reading a snapshot persisted the parent plan's values into it.
 *
 * The invariant asserted here is the narrow, checkable one: after a read, a
 * mapped JSON column still holds exactly what hydration put there.
 */
class ReadDoesNotDirtyEntityTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string, string}>
     */
    public static function accessorProvider(): array
    {
        return [
            'user preferences' => [UserEntity::class, 'preferences', 'getPreferences'],
            'plan config' => [PlanEntity::class, 'config', 'getConfig'],
            'plan snapshot config' => [PlanSnapshotEntity::class, 'config', 'getConfig'],
        ];
    }

    /**
     * @dataProvider accessorProvider
     *
     * @param class-string $class
     */
    public function testReadingLeavesTheMappedColumnUntouched(
        string $class,
        string $property,
        string $getter,
    ): void {
        $reflection = new ReflectionClass($class);

        // Stand in for Doctrine: build without the constructor and write the
        // column exactly as hydration would.
        $entity = $reflection->newInstanceWithoutConstructor();

        $field = $this->mappedProperty($reflection, $property);

        $stored = ['memories' => false];
        $field->setValue($entity, $stored);

        $entity->{$getter}();
        $entity->{$getter}();

        $this->assertSame(
            $stored,
            $field->getValue($entity),
            $class . '::' . $getter . '() wrote to the mapped column `'
                . $property . '`. Doctrine reads that as a change on every '
                . 'request — cache the value object in an unmapped property.'
        );
    }

    /**
     * @dataProvider accessorProvider
     *
     * @param class-string $class
     */
    public function testTheValueObjectIsBuiltOnceAndReused(
        string $class,
        string $property,
        string $getter,
    ): void {
        $reflection = new ReflectionClass($class);
        $entity = $reflection->newInstanceWithoutConstructor();

        $this->mappedProperty($reflection, $property)
            ->setValue($entity, ['memories' => false]);

        $this->assertSame(
            $entity->{$getter}(),
            $entity->{$getter}(),
            $class . '::' . $getter . '() rebuilds its value object on every '
                . 'call. Callers compare these by identity.'
        );
    }

    /**
     * Resolves the property through the hierarchy and proves it really is a
     * mapped column — otherwise this test could pass against the cache field.
     */
    private function mappedProperty(
        ReflectionClass $reflection,
        string $name,
    ): ReflectionProperty {
        $declaring = $reflection;

        while (!$declaring->hasProperty($name)) {
            $parent = $declaring->getParentClass();

            $this->assertNotFalse(
                $parent,
                $reflection->getName() . ' has no property ' . $name
            );

            $declaring = $parent;
        }

        $property = $declaring->getProperty($name);

        $this->assertNotEmpty(
            $property->getAttributes(Column::class),
            $declaring->getName() . '::$' . $name . ' is not a mapped column.'
        );

        return $property;
    }
}
