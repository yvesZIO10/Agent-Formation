<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\AiModels;

use Ai\Domain\Entities\AiModelEntity;
use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\Api\AdminApi;

/** The models of the platform, for the administrator: /admin/api/ai-models. */
#[Path('/ai-models')]
abstract class AiModelsApi extends AdminApi
{
    /** @return array<string,mixed> */
    public static function view(AiModelEntity $model): array
    {
        return [
            'id' => (string) $model->getId(),
            'provider' => $model->getProvider(),
            'key' => $model->getModelKey(),
            'type' => $model->getType(),
            'name' => $model->getName(),
            'label' => $model->getLabel(),
            'description' => $model->getDescription(),
            'facts' => $model->getFacts(),
            'supported_efforts' => $model->supportedEfforts(),
            'efforts' => $model->getEfforts(),
            'default_effort' => $model->getDefaultEffort(),
            'enabled' => $model->isEnabled(),
            'plans' => $model->getPlans(),
            'can_converse' => $model->canConverse(),
            'position' => $model->getPosition(),
        ];
    }
}
