<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Persistence;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

/** Replace immutable embedded snapshots without detaching the shared entity. */
final class ManagedEntityRefresh
{
    public static function refresh(EntityManagerInterface $em, object $entity, ?LockMode $lock = null): void
    {
        $metadata = $em->getClassMetadata($entity::class);
        foreach ($metadata->embeddedClasses as $property => $mapping) {
            if (str_contains($property, '.') || empty($mapping['class'])) {
                continue;
            }
            $declaring = $metadata->getReflectionClass();
            while (!$declaring->hasProperty($property) && $declaring->getParentClass()) {
                $declaring = $declaring->getParentClass();
            }
            $field = $declaring->getProperty($property);
            if ($field->isReadOnly()) {
                continue;
            }
            $type = new \ReflectionClass($mapping['class']);
            $hasReadonly = false;
            foreach ($type->getProperties() as $member) {
                if ($member->isReadOnly()) {
                    $hasReadonly = true;
                    break;
                }
            }
            if ($hasReadonly) {
                $field->setValue($entity, $type->newInstanceWithoutConstructor());
            }
        }
        $em->refresh($entity, $lock);
    }
}
