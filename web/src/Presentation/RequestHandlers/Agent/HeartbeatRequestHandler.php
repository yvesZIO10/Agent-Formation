<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\WorkstationSupervision;
use Agent\Domain\Entities\WorkstationEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Live telemetry heartbeat from the Windows workstation agent (Lot 9, PR 1):
 * reports agent version, OS, runtime state, free disk space and optional health metrics,
 * and receives whether an agent upgrade is expected.
 */
#[Route(path: '/heartbeat', method: RequestMethod::POST)]
class HeartbeatRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkstationSupervision $supervision,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workstation = $this->workstation($request);
        $payload = $this->payload($request);

        $this->validator->validate($payload, [
            'agent_version' => 'nullable|string|max:32',
            'os_version' => 'nullable|string|max:120',
            'state' => 'nullable|in:' . implode(',', WorkstationEntity::RUNTIME_STATES),
            'disk_free_mb' => 'nullable|integer|min:0',
            'last_error' => 'nullable|string|max:500',
            'metrics' => 'nullable|array',
        ]);

        $metrics = null;
        if (isset($payload['metrics']) && is_array($payload['metrics'])) {
            $encoded = json_encode($payload['metrics']);
            if ($encoded === false || strlen($encoded) > 4096) {
                throw new HttpException(
                    message: 'Les métriques de télémétrie dépassent la taille maximale (4 Ko).',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    param: 'metrics',
                    errorCode: 'invalid_metrics',
                );
            }
            $metrics = $payload['metrics'];
        }

        $workstation->recordHeartbeat(
            is_string($payload['agent_version'] ?? null) ? $payload['agent_version'] : null,
            is_string($payload['os_version'] ?? null) ? $payload['os_version'] : null,
            is_string($payload['state'] ?? null) ? $payload['state'] : null,
            isset($payload['disk_free_mb']) && is_int($payload['disk_free_mb']) ? $payload['disk_free_mb'] : null,
            is_string($payload['last_error'] ?? null) ? $payload['last_error'] : null,
            $metrics,
            array_key_exists('last_error', $payload),
        );

        $target = $this->supervision->targetAgentVersion();

        return new JsonResponse([
            'ok' => true,
            'server_time' => time(),
            'live_status' => $workstation->liveStatus($target),
            'target_agent_version' => $target,
            'update_required' => $workstation->isOutdated($target),
        ], headers: ['Cache-Control' => 'no-store']);
    }
}
