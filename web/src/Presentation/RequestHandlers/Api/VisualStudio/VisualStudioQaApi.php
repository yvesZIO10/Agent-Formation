<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\VisualStudio;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Option\Infrastructure\OptionResolver;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Api;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Path('/visual-studio/qa')]
abstract class VisualStudioQaApi extends Api
{
    public function __construct(
        protected ModelRegistry $registry,
        protected OptionResolver $resolver,

        #[Inject('option.features.imagine.is_enabled')]
        protected bool $isImagineEnabled = false,

        #[Inject('option.features.video.is_enabled')]
        protected bool $isVideoEnabled = false,

        #[Inject('option.features.voiceover.is_enabled')]
        protected bool $isVoiceoverEnabled = false
    ) {}

    protected function denyUnlessQaEnabled(ServerRequestInterface $request): void
    {
        /** @var ?UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        if (!$user || $user->getRole() !== Role::ADMIN) {
            throw new HttpException('QA dry run is not available.', StatusCode::FORBIDDEN);
        }

        if (env('ENVIRONMENT') !== 'prod') {
            return;
        }

        $enabled = $this->resolver->canResolve('option.visual_studio.qa_dry_run.enabled')
            && (bool) $this->resolver->resolve('option.visual_studio.qa_dry_run.enabled');

        if (!$enabled) {
            throw new HttpException('QA dry run is not available.', StatusCode::FORBIDDEN);
        }
    }

    protected function denyUnlessFeatureEnabled(string $type): void
    {
        $enabled = match ($type) {
            'image' => $this->isImagineEnabled,
            'video' => $this->isVideoEnabled,
            'tts' => $this->isVoiceoverEnabled,
            default => false,
        };

        if (!$enabled) {
            throw new HttpException('Feature is disabled for this workspace.', StatusCode::FORBIDDEN);
        }
    }

    protected function assertModelAvailable(WorkspaceEntity $workspace, string $model, string $type): array
    {
        $entry = $this->findModel($model, $type);

        if (!$entry) {
            throw new HttpException('Model is not available for this media type.', StatusCode::FORBIDDEN);
        }

        if (!$workspace->isModelGranted($model)) {
            throw new HttpException('Model is not available in this workspace.', StatusCode::FORBIDDEN);
        }

        return $entry;
    }

    protected function shouldForceFailure(object $payload): bool
    {
        $scenario = strtolower(trim((string) ($payload->qa_scenario ?? '')));

        return in_array($scenario, ['fail', 'failure', 'error'], true);
    }

    protected function normalizePayload(ServerRequestInterface $request): object
    {
        return (object) ($request->getParsedBody() ?: []);
    }

    protected function payloadToArray(object $payload): array
    {
        return json_decode(json_encode($payload), true) ?: [];
    }

    private function findModel(string $key, string $type): ?array
    {
        foreach ($this->registry['directory'] as $service) {
            if (!$this->resolver->canResolve('option.' . $service['key'])) {
                continue;
            }

            foreach ($service['models'] ?? [] as $model) {
                if (
                    ($model['key'] ?? null) === $key
                    && ($model['type'] ?? null) === $type
                    && ($model['enabled'] ?? false)
                ) {
                    return $model;
                }
            }
        }

        return null;
    }
}
