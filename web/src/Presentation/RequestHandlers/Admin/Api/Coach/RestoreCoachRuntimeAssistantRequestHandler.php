<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Coach;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Progression\Application\Services\CoachRuntimeAssistantResolver;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/runtime-assistant/restore', method: RequestMethod::POST)]
final class RestoreCoachRuntimeAssistantRequestHandler extends CoachApi implements RequestHandlerInterface
{
    public function __construct(
        private CoachRuntimeAssistantResolver $resolver
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->resolver->restoreDefaults();

        return new JsonResponse(
            [
                'object' => 'coach_runtime_assistant',
                'runtime' => $this->resolver->diagnostics(),
            ],
            StatusCode::OK
        );
    }
}
