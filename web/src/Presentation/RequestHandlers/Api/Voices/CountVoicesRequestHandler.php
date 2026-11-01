<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Voices;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\CountResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Voice\Application\Commands\CountVoicesCommand;
use Voice\Domain\ValueObjects\Status;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/count', method: RequestMethod::GET)]
class CountVoicesRequestHandler extends VoiceApi implements
    RequestHandlerInterface
{
    private array $models = [];
    public function __construct(
        private Dispatcher $dispatcher,
        private ModelRegistry $registry,
    ) {
        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] as $model) {
                if ($model['type'] === 'tts' && ($model['enabled'] ?? false)) {
                    $this->models[] = $model['key'];
                }
            }
        }
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $params = (object) $request->getQueryParams();

        $cmd = new CountVoicesCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->user = $user;
        $cmd->workspace = $ws;

        if ($this->models) {
            $cmd->setModels(...$this->resolveModels($ws, $params));
        }

        if (property_exists($params, 'owner')) {
            if ($params->owner === 'workspace' && $ws->getOwner()->getId()->equals($user->getId())) {
                $cmd->combined = false;
                $cmd->workspace = $ws;
                $cmd->user = null;
            } elseif ($params->owner === 'me') {
                $cmd->combined = false;
                $cmd->user = $user;
                $cmd->workspace = null;
            }
        }

        if (property_exists($params, 'provider')) {
            $cmd->setProvider($params->provider);
        }

        if (property_exists($params, 'tone')) {
            $cmd->setTone($params->tone);
        }

        if (property_exists($params, 'use_case')) {
            $cmd->setUseCase($params->use_case);
        }

        if (property_exists($params, 'gender')) {
            $cmd->setGender($params->gender);
        }

        if (property_exists($params, 'accent')) {
            $cmd->setAccent($params->accent);
        }

        if (property_exists($params, 'language')) {
            $cmd->setLanguageCode($params->language);
        }

        if (property_exists($params, 'query') && $params->query) {
            $cmd->query = $params->query;
        }

        /** @var int */
        $count = $this->dispatcher->dispatch($cmd);
        return new JsonResponse(new CountResource($count));
    }

    /** @return array<string> */
    private function resolveModels(WorkspaceEntity $ws, object $params): array
    {
        $requested = property_exists($params, 'model')
            ? trim((string) $params->model)
            : '';
        $config = $ws->getSubscription()?->getPlan()->getConfig();
        $grantedModels = $this->models;

        if ($config && $config->models !== null) {
            $grantedModels = array_values(array_filter(
                $grantedModels,
                fn($model) => isset($config->models[$model]) && $config->models[$model]
            ));
        }

        if ($requested !== '') {
            if (!in_array($requested, $grantedModels, true)) {
                throw new ValidationException(
                    'Model not available in this workspace',
                    'model'
                );
            }

            return [$requested];
        }

        if ($config && !isset($params->all) && $config->models !== null) {
            return $grantedModels;
        }

        return $this->models;
    }
}
