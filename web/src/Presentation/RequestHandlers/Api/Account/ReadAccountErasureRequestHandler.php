<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Domain\Entities\UserEntity;

#[Route(path: '/erasure', method: RequestMethod::GET)]
final class ReadAccountErasureRequestHandler extends AccountApi implements
    RequestHandlerInterface
{
    public function __construct(
        private PrivacyErasureOrchestratorInterface $orchestrator
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        return new JsonResponse([
            'preview' => $this->orchestrator->preview($user),
            'receipt' => $this->orchestrator->status($user),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
