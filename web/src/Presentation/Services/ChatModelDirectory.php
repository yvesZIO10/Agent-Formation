<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Services\ModelRegistry;
use stdClass;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Chat model catalogue as the composer needs it: enabled LLMs, filtered by the
 * workspace plan, tagged with their category. Shared so every surface hosting
 * the Chat composer offers exactly the same choices.
 */
final readonly class ChatModelDirectory
{
    public const CATEGORIES = [
        'instant' => [
            'label' => 'Instant',
            'description' => 'Fast for simple questions.',
        ],
        'standard' => [
            'label' => 'Standard',
            'description' => 'Balanced, recommended for everyday use.',
        ],
        'pro' => [
            'label' => 'Pro',
            'description' => 'Best quality for documents and analysis.',
        ],
        'expert' => [
            'label' => 'Expert',
            'description' => 'Strong reasoning for complex requests.',
        ],
    ];

    public function __construct(
        private ModelRegistry $registry,
        #[Inject('option.features.chat.model_categories')]
        private mixed $modelCategories = [],
    ) {
    }

    /** @return list<array<string,mixed>> */
    public function services(?WorkspaceEntity $workspace): array
    {
        $categories = $this->normalizeCategories($this->modelCategories);
        $granted = $workspace?->getSubscription()?->getPlan()->getConfig()->models;

        $services = [];
        foreach ($this->registry['directory'] as $service) {
            $models = array_filter(
                $service['models'],
                static fn(array $model): bool => $model['type'] === 'llm' && ($model['enabled'] ?? false),
            );

            array_walk(
                $models,
                function (array &$model) use ($granted, $categories): void {
                    unset($model['rates']);
                    $model['granted'] = $granted === null || ($granted[$model['key']] ?? false);
                    $category = $categories[(string) ($model['key'] ?? '')] ?? 'standard';
                    $model['chat_category'] = $category;
                    $model['chat_category_label'] = self::CATEGORIES[$category]['label'];
                    $model['chat_category_description'] = __(self::CATEGORIES[$category]['description']);
                },
            );
            $models = array_values($models);

            if ($models === []) {
                continue;
            }

            $service['models'] = $models;
            $services[] = array_intersect_key($service, array_flip(['key', 'name', 'icon', 'models']));
        }

        return $services;
    }

    /** @return array<string,string> */
    private function normalizeCategories(mixed $value): array
    {
        if ($value instanceof stdClass) {
            $value = (array) $value;
        }
        if (!is_array($value)) {
            return [];
        }

        $categories = [];
        foreach ($value as $model => $category) {
            if (!is_scalar($model) || !is_scalar($category)) {
                continue;
            }
            $category = (string) $category;
            if (!array_key_exists($category, self::CATEGORIES)) {
                continue;
            }
            $categories[(string) $model] = $category;
        }

        return $categories;
    }
}
