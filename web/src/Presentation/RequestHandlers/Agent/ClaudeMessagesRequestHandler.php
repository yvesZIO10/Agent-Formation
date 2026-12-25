<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\RunUsage;
use Agent\Application\WorkstationAudit;
use Agent\Domain\Entities\AgentRunEntity;
use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\AgentLimits;
use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\Credits;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;

/**
 * A Messages request passes through, with the key of the platform. The body
 * and the answer hold screenshots and what is on them: they are not logged,
 * audited, stored or put in an exception, on success as on failure.
 *
 * A run pays for what Anthropic served, and nothing else: no answer, no cost.
 */
#[Route(path: '/runs/[uuid:id]/claude/messages', method: RequestMethod::POST)]
class ClaudeMessagesRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    /** Under the 32 MB of the API, and under client_max_body_size in docker/nginx.conf. */
    public const MAX_BODY_BYTES = 30 * 1024 * 1024;

    /** What the agent can do something about. The rest is ours: key, rate limit, outage. */
    private const CALLER_FAULTS = [400, 413, 422];

    /** Per-run burst cap (requests per minute) to bound runaway agent loops. */
    private const REQUESTS_PER_MINUTE_PER_RUN = 120;

    public function __construct(
        private EntityManagerInterface $em,
        private ClaudeRelay $relay,
        private RunUsage $usage,
        private WorkstationAudit $audit,
        private Credits $credits,
        private CreditMeter $meter,
        private PersistentRateLimiter $limiter,
        private AgentLimits $limits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);
        $decision = $this->limiter->consume('agent-claude-run', (string) $run->getId(), self::REQUESTS_PER_MINUTE_PER_RUN, 60);
        if (!$decision->allowed) {
            return new JsonResponse(
                ['code' => 'too_many_requests', 'message' => 'Too many AI requests for this run. Slow down and retry.'],
                StatusCode::TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $decision->retryAfter)],
            );
        }
        $this->ensureCanRun($request, $run);

        $body = $this->body($request, self::MAX_BODY_BYTES);
        $model = $this->allowedModel($body);

        if (!$this->relay->isConfigured()) {
            return $this->unavailable($request, $run, $model, 'not_configured');
        }

        try {
            $answer = $this->relay->send($body);
        } catch (ClientExceptionInterface) {
            return $this->unavailable($request, $run, $model, 'unreachable');
        }

        $status = $answer->getStatusCode();

        if ($status === 200) {
            $tokens = $this->tokensOf((string) $answer->getBody());

            return $tokens === null
                ? $this->unavailable($request, $run, $model, 'unreadable')
                : $this->served($request, $run, $model, $tokens, $answer);
        }

        if (!in_array($status, self::CALLER_FAULTS, true)) {
            return $this->unavailable($request, $run, $model, 'upstream_' . $status, $answer->getHeaderLine('Retry-After'));
        }

        $this->audit->record($this->workstation($request), 'agent.relay', 'agent_run', (string) $run->getId(), 'denied', [
            'model' => $model,
            'upstream_status' => $status,
        ]);

        return $this->passedOn($answer);
    }

    private function ensureCanRun(ServerRequestInterface $request, AgentRunEntity $run): void
    {
        if (!$run->isRunning()) {
            throw new HttpException(
                message: 'This run is over.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'run_finished',
            );
        }

        $workstation = $this->workstation($request);
        $workspace = $workstation->getWorkspace();
        if ($workspace->getEntitledSubscription() === null) {
            throw new HttpException(
                message: 'This company has no active subscription.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'subscription_required',
            );
        }

        $this->limits->assertRunning($workspace->getId());

        // Enforce unified credit balance & per-member cap before forwarding to Anthropic.
        $this->credits->assertCanConsume($workspace, null, $workstation->getUser()->getId());
    }

    /** Streaming is refused: the usage comes from the final answer, read here. */
    private function allowedModel(string $body): string
    {
        $data = json_decode($body);

        if (!is_object($data) || !is_array($data->messages ?? null)) {
            throw new HttpException(
                message: 'A Messages request is expected.',
                statusCode: StatusCode::BAD_REQUEST,
                param: 'messages',
            );
        }

        if (!RunUsage::isAllowedModel($data->model ?? null)) {
            throw new HttpException(
                message: 'This model is not allowed.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'model',
                errorCode: 'model_not_allowed',
            );
        }

        if (!empty($data->stream)) {
            throw new HttpException(
                message: 'Streaming is not available.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'stream',
                errorCode: 'stream_not_supported',
            );
        }

        return $data->model;
    }

    /** @return array{input:int,output:int,cache_read:int,cache_write:int}|null */
    private function tokensOf(string $answer): ?array
    {
        $usage = json_decode($answer)->usage ?? null;

        if (!is_object($usage) || !is_int($usage->input_tokens ?? null) || !is_int($usage->output_tokens ?? null)) {
            return null;
        }

        return [
            'input' => $usage->input_tokens,
            'output' => $usage->output_tokens,
            'cache_read' => (int) ($usage->cache_read_input_tokens ?? 0),
            'cache_write' => (int) ($usage->cache_creation_input_tokens ?? 0),
        ];
    }

    /** @param array{input:int,output:int,cache_read:int,cache_write:int} $tokens */
    private function served(
        ServerRequestInterface $request,
        AgentRunEntity $run,
        string $model,
        array $tokens,
        ResponseInterface $answer,
    ): ResponseInterface {
        $workstation = $this->workstation($request);
        $cost = $this->usage->add($run, $model, $tokens);
        $this->meter->charge(
            'text',
            [
                "anthropic/{$model}:input" => $tokens['input'],
                "anthropic/{$model}:output" => $tokens['output'],
                "anthropic/{$model}:cache_read" => $tokens['cache_read'],
                "anthropic/{$model}:cache_write" => $tokens['cache_write'],
            ],
            $model,
            $workstation->getWorkspace(),
            $workstation->getUser(),
        );

        $this->audit->record($workstation, 'agent.relay', 'agent_run', (string) $run->getId(), 'success', [
            'model' => $model,
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'cost_micro_usd' => $cost,
        ]);

        return $this->passedOn($answer);
    }

    private function passedOn(ResponseInterface $answer): ResponseInterface
    {
        return (new Response(status: StatusCode::from($answer->getStatusCode())))
            ->withBody($answer->getBody())
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }

    /** Not the fault of the agent, not charged to the company: try again later. */
    private function unavailable(
        ServerRequestInterface $request,
        AgentRunEntity $run,
        string $model,
        string $reason,
        string $retryAfter = '',
    ): ResponseInterface {
        $this->audit->record($this->workstation($request), 'agent.relay', 'agent_run', (string) $run->getId(), 'failure', [
            'model' => $model,
            'reason' => $reason,
        ]);

        return new JsonResponse(
            ['code' => 'service_unavailable', 'message' => function_exists('__') ? __('The AI service cannot be reached for now.') : 'Le service IA est momentanément indisponible.'],
            StatusCode::SERVICE_UNAVAILABLE,
            ['Retry-After' => $retryAfter !== '' ? $retryAfter : '30'],
        );
    }
}
