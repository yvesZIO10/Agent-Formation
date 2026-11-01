<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Canva désactivé par l'option globale ou par le forfait : l'API refuse,
 * comme la page. Sans ce garde, un espace dont le forfait exclut Canva
 * gardait le CRUD complet et le partage public par l'API.
 */
class VisualStudioFeatureMiddleware implements MiddlewareInterface
{
    public function __construct(
        #[Inject('option.features.visual_studio.is_enabled')]
        private bool $isEnabled = true,
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        if ($this->isAllowed($request->getAttribute(WorkspaceEntity::class))) {
            return $handler->handle($request);
        }

        return new JsonResponse(
            [
                'code' => 'visual_studio_disabled',
                'message' => __('Canva isn’t available in this workspace.'),
            ],
            StatusCode::FORBIDDEN
        );
    }

    private function isAllowed(?WorkspaceEntity $workspace): bool
    {
        if (!$this->isEnabled) {
            return false;
        }

        $subscription = $workspace?->getSubscription();

        if (!$subscription) {
            return true;
        }

        return (bool) ($subscription->getPlan()->getConfig()->visualStudio->isEnabled ?? true);
    }
}
