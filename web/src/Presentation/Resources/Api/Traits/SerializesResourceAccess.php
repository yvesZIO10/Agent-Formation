<?php

declare(strict_types=1);

namespace Presentation\Resources\Api\Traits;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Presentation\Security\AccessSerializationContext;

trait SerializesResourceAccess
{
    /** @return array<string,mixed> */
    private function resourceAccessEnvelope(object $resource): array
    {
        $viewer = AccessSerializationContext::viewer();
        if ($viewer === null) {
            return [];
        }
        try {
            /** @var AccessDecisionService $access */
            $access = \Application::make(AccessDecisionService::class);
            $decision = $access->decide($viewer, $resource, requestedCapability: AccessCapability::READ);
        } catch (\Throwable) {
            return [];
        }

        $envelope = [
            'access' => $decision->jsonSerialize(),
            'publication' => ['state' => strtoupper($decision->publication->value)],
        ];
        if (method_exists($resource, 'getDeletedAt') && method_exists($resource, 'getPurgeAt')) {
            $envelope['trash'] = [
                'deleted_at' => $resource->getDeletedAt()?->getTimestamp(),
                'purge_at' => $resource->getPurgeAt()?->getTimestamp(),
            ];
        }

        return $envelope;
    }

    private function canSerializeResource(object $resource): bool
    {
        $viewer = AccessSerializationContext::viewer();
        if ($viewer === null) {
            return true;
        }
        try {
            /** @var AccessDecisionService $access */
            $access = \Application::make(AccessDecisionService::class);
            return $access->isGranted(AccessCapability::READ, $viewer, $resource);
        } catch (\Throwable) {
            return false;
        }
    }
}
