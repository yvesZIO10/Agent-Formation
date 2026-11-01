<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Services;

use Ai\Domain\ValueObjects\Model;
use Workspace\Domain\Entities\WorkspaceEntity;

class WorkspaceModelAccessService
{
    public function __construct(
        private ModelRegistry $registry,
    ) {}

    public function getAccessibleServices(WorkspaceEntity $workspace, string $type): array
    {
        $granted = $this->getGrantedModels($workspace);
        $services = [];

        foreach ($this->registry['directory'] as $service) {
            $models = array_filter(
                $service['models'],
                fn(array $model): bool => ($model['type'] ?? null) === $type
                    && ($model['enabled'] ?? false)
                    && ($granted === null || ($granted[$model['key']] ?? false))
            );

            if (count($models) === 0) {
                continue;
            }

            $service['models'] = array_map(
                fn(array $model): array => array_intersect_key(
                    $model,
                    array_flip(['key', 'name'])
                ),
                array_values($models)
            );

            $services[] = array_intersect_key(
                $service,
                array_flip(['key', 'name', 'models'])
            );
        }

        return $services;
    }

    public function getAccessibleKeys(WorkspaceEntity $workspace, string $type): array
    {
        $keys = [];

        foreach ($this->getAccessibleServices($workspace, $type) as $service) {
            foreach ($service['models'] as $model) {
                $keys[] = $model['key'];
            }
        }

        return $keys;
    }

    /**
     * @param bool $offStillRuns An Agent runs on its provider's own runtime, not on the
     *     registry's chat service: its model may be switched off for the chat (15/10, all
     *     text through OpenRouter) and still be granted to the workspace.
     */
    public function isAccessible(
        WorkspaceEntity $workspace,
        string|Model $model,
        ?string $type = null,
        bool $offStillRuns = false,
    ): bool {
        $key = $model instanceof Model ? $model->value : $model;

        if (!$key) {
            return false;
        }

        $granted = $this->getGrantedModels($workspace);
        if ($granted !== null && !($granted[$key] ?? false)) {
            return false;
        }

        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] as $candidate) {
                if (($candidate['key'] ?? null) !== $key) {
                    continue;
                }

                if (!$offStillRuns && !($candidate['enabled'] ?? false)) {
                    return false;
                }

                return $type === null || ($candidate['type'] ?? null) === $type;
            }
        }

        return false;
    }

    private function getGrantedModels(WorkspaceEntity $workspace): ?array
    {
        $subscription = $workspace->getSubscription();

        if (!$subscription) {
            return [];
        }

        return $subscription->getPlan()->getConfig()->models;
    }
}
