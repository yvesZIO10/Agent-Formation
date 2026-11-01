<?php

declare(strict_types=1);

namespace Presentation\Services;

use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The list of chat models a page's model picker renders: the enabled LLMs from
 * the registry, grouped by service, each flagged with whether the workspace's
 * plan grants it.
 *
 * Extracted from ChatView when the preset wizard grew a picker of its own — the
 * two must offer the same models, and a shared method is the only way to
 * guarantee that.
 */
class ModelDirectory
{
    public function __construct(
        private ModelRegistry $registry,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function forWorkspace(WorkspaceEntity $workspace): array
    {
        $granted = [];
        $sub = $workspace->getSubscription();

        if ($sub) {
            $granted = $sub->getPlan()->getConfig()->models;
        }

        $services = [];
        foreach ($this->registry['directory'] as $service) {
            $models = array_filter(
                $service['models'],
                fn($model) => $model['type'] === 'llm'
                    && ($model['enabled'] ?? false)
            );

            array_walk(
                $models,
                function (&$model) use ($granted) {
                    unset($model['rates']);
                    $model['granted'] = $granted === null
                        || ($granted[$model['key']] ?? false);
                }
            );

            $models = array_values($models);

            if (count($models) === 0) {
                continue;
            }

            $service['models'] = $models;

            $accepted = ['key', 'name', 'icon', 'models'];
            $services[] = array_intersect_key($service, array_flip($accepted));
        }

        return $services;
    }
}
