<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\MediaAssets;
use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Http\Message\CallbackStream;
use Presentation\Resources\Api\TrainingRequestResource;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Lot 11, PR 11.4: Real-time Server-Sent Events stream for a paired Windows workstation.
 * Delivers queued training requests (`event: request`) and C18 pause resume signals
 * (`event: resume`) with sub-second latency, scoped strictly to this workstation's
 * workspace and owner. Supports `?wait=0` for deterministic tests and automatic
 * client fallback to 5s polling.
 */
#[Route(path: '/stream', method: RequestMethod::GET)]
class StreamRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    /** Kept short so PHP-FPM workers are released rapidly under concurrent workstation fleets. */
    private const MAX_WAIT = 10;
    private const POLL_MICROSECONDS = 600_000;
    private const PING_SECONDS = 8;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaAssets $media,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $ws = $this->workstation($request);
        $agentVer = trim($request->getHeaderLine('X-Agent-Version'));
        $agentOs = trim($request->getHeaderLine('X-Agent-Os'));
        if ($agentVer !== '' || $agentOs !== '') {
            $ws->recordHeartbeat(
                $agentVer !== '' ? $agentVer : null,
                $agentOs !== '' ? $agentOs : null,
            );
            $this->em->flush();
        }

        $query = $request->getQueryParams();
        $wait = min(self::MAX_WAIT, max(0, (int) ($query['wait'] ?? self::MAX_WAIT)));
        $runIdFilter = is_string($query['run_id'] ?? null) ? trim($query['run_id']) : null;
        if ($runIdFilter === '') {
            $runIdFilter = null;
        }

        $response = (new Response())
            ->withHeader('Content-Type', 'text/event-stream; charset=utf-8')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Accel-Buffering', 'no');

        if ($wait === 0) {
            $frame = $this->nextFrame($ws, $runIdFilter);
            if ($frame !== null) {
                $response->getBody()->write($frame);
            }

            return $response;
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $wsId = $ws->getId()->getValue();

        return $response->withBody(new CallbackStream(fn() => $this->stream($wsId, $runIdFilter, $wait)));
    }

    private function stream(mixed $wsId, ?string $runIdFilter, int $wait): string
    {
        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        $end = microtime(true) + $wait;
        $ping = microtime(true) + self::PING_SECONDS;
        echo "retry: 2000\n\n";
        flush();

        while (microtime(true) < $end && !connection_aborted()) {
            $this->em->clear();
            $ws = $this->em->find(WorkstationEntity::class, $wsId);
            if (!$ws instanceof WorkstationEntity || !$ws->isActive()) {
                echo self::encode('revoked', ['reason' => 'workstation_revoked']);
                flush();
                break;
            }

            $frame = $this->nextFrame($ws, $runIdFilter);
            if ($frame !== null) {
                echo $frame;
                flush();
                break;
            }

            if (microtime(true) >= $ping) {
                echo ": ping\n\n";
                flush();
                $ping = microtime(true) + self::PING_SECONDS;
            }
            usleep(self::POLL_MICROSECONDS);
        }

        return '';
    }

    private function nextFrame(WorkstationEntity $ws, ?string $runIdFilter): ?string
    {
        // 1. Check if a paused/resumed run belonging to this workstation has a human decision ready (C18).
        $runs = $this->em->getRepository(AgentRunEntity::class)->findBy(
            ['workstation' => $ws, 'workspace' => $ws->getWorkspace()],
            ['startedAt' => 'DESC'],
            5,
        );
        foreach ($runs as $run) {
            $rid = (string) $run->getId();
            if ($runIdFilter !== null && $rid !== $runIdFilter) {
                continue;
            }
            $tr = $run->getTrainingRequest();
            if ($run->getStatus() === AgentRunStatus::RUNNING && $tr->getResumedAt() !== null && $tr->getPauseResponse() !== null) {
                $consumed = $tr->consumePauseResponse();
                $this->em->flush();
                if ($consumed !== null) {
                    return self::encode('resume', [
                        'run_id' => $rid,
                        'request_id' => (string) $tr->getId(),
                        'action' => 'resume',
                        'response' => $consumed['response'],
                        'resume_from_step' => $consumed['resume_from_step'],
                    ]);
                }
            }
            if ($runIdFilter !== null && $run->getStatus() === AgentRunStatus::STOPPED) {
                return self::encode('resume', [
                    'run_id' => $rid,
                    'request_id' => (string) $tr->getId(),
                    'action' => 'cancel',
                    'response' => null,
                    'resume_from_step' => null,
                ]);
            }
        }

        if ($runIdFilter !== null) {
            return null;
        }

        // 2. Otherwise check for the oldest queued request belonging to this workstation's owner & workspace.
        $owner = $ws->getUser();
        if ($owner === null) {
            return null;
        }

        $waiting = $this->em->getRepository(TrainingRequestEntity::class)->findBy(
            [
                'workspace' => $ws->getWorkspace(),
                'status' => TrainingRequestStatus::waitingForARun(),
                'requestedBy' => $owner,
                'executionTarget' => TrainingRequestEntity::EXECUTION_TARGET_WORKSTATION,
            ],
            ['createdAt' => 'ASC', 'id.value' => 'ASC'],
            20,
        );
        $here = (string) $ws->getId();
        foreach ($waiting as $candidate) {
            if ($candidate->getStatus() !== TrainingRequestStatus::RETOUCH_QUEUED || $this->media->filmedOn($candidate) === $here) {
                $payload = json_decode(json_encode(new TrainingRequestResource($candidate), JSON_THROW_ON_ERROR), true);

                return self::encode('request', is_array($payload) ? $payload : []);
            }
        }

        return null;
    }

    /** @param array<string,mixed> $data */
    private static function encode(string $event, array $data): string
    {
        return 'event: ' . $event . "\n"
            . 'data: ' . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            . "\n\n";
    }
}
