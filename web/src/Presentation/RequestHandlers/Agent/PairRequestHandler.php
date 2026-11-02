<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\WorkstationAudit;
use Agent\Application\WorkstationPairing;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\Resources\Api\WorkstationResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Security\PersistentRateLimiter;

/** A pairing code against a workstation token: the token shows here, once. */
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/pair', method: RequestMethod::POST)]
class PairRequestHandler extends AgentApi implements RequestHandlerInterface
{
    private const ATTEMPTS = 10;
    private const WINDOW_SECONDS = 900;

    public function __construct(
        private PersistentRateLimiter $limiter,
        private Validator $validator,
        private WorkstationPairing $pairing,
        private WorkstationAudit $workstationAudit,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $decision = $this->limiter->consume(
            'agent.pair.ip.quarter_hour',
            (string) ($request->getAttribute(ClientIpMiddleware::class) ?: 'unknown'),
            self::ATTEMPTS,
            self::WINDOW_SECONDS,
        );

        if (!$decision->allowed) {
            return new JsonResponse(
                ['code' => 'too_many_attempts', 'message' => 'Too many requests. Please try again later.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $decision->retryAfter],
            );
        }

        $payload = $this->payload($request);
        $this->validator->validate($payload, ['code' => 'required|string|max:32']);

        $workstation = $this->pairing->exchange($payload['code']);

        if ($workstation === null) {
            $this->audit->recordBestEffort('agent.pairing.exchanged', 'denied', 'anonymous', null, 'pairing_code', null);

            throw new HttpException(
                message: 'This code is unknown, expired or already used.',
                statusCode: StatusCode::NOT_FOUND,
                param: 'code',
                errorCode: 'pairing_code_invalid',
            );
        }

        $this->workstationAudit->record($workstation, 'agent.pairing.exchanged', 'workstation', (string) $workstation->getId());

        return new JsonResponse(
            ['token' => $workstation->getToken(), 'workstation' => new WorkstationResource($workstation)],
            StatusCode::CREATED,
            ['Cache-Control' => 'no-store'],
        );
    }
}
