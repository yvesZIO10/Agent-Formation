<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\RunUsage;
use Agent\Infrastructure\ScreenMessages;
use Ai\Application\ModuleModels;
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
        private ModuleModels $modules,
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
        [$model, $provider, $body, $screen] = $this->asSet($this->allowedModel($body), $body);

        if (!$this->relay->isConfigured($provider)) {
            return $this->unavailable($request, $run, $model, 'not_configured');
        }

        try {
            $answer = $this->relay->send($body, provider: $provider);
        } catch (ClientExceptionInterface) {
            return $this->unavailable($request, $run, $model, 'unreachable');
        }

        $status = $answer->getStatusCode();

        if ($status === 200) {
            $tokens = $this->tokensOf((string) $answer->getBody());

            return $tokens === null
                ? $this->unavailable($request, $run, $model, 'unreadable')
                : $this->served($request, $run, $model, $provider, $tokens, $answer, $screen);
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

    /**
     * The agent names a model by its part: Sonnet finds its way in the software and writes the scenario, Haiku watches
     * the filming. The back office says which one plays it, so a change needs no new agent on the workstations.
     *
     * @return array{string, string, string, ?ScreenMessages} The model, its provider, the body to send (as it came when
     *                                                        nothing changes), and what turns the answer back.
     */
    private function asSet(string $asked, string $body): array
    {
        $set = $this->modules->of(str_starts_with($asked, 'claude-haiku-') ? ModuleModels::GUARD : ModuleModels::CAPTURE);
        $model = $set['model'] ?? $asked;
        if ($model === $asked && $set['effort'] === null) {
            return [$asked, 'anthropic', $body, null];
        }
        $data = json_decode($body);
        $data->model = $model;
        if ($set['effort'] !== null) {
            $data->output_config = (object) ['effort' => $set['effort'], ...array_diff_key((array) ($data->output_config ?? []), ['effort' => 1])];
        }
        $screen = $set['provider'] === 'anthropic' ? null : new ScreenMessages($set['provider'], $model);

        return [
            $model,
            $set['provider'],
            json_encode($screen?->request($data) ?? $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            $screen,
        ];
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
        string $provider,
        array $tokens,
        ResponseInterface $answer,
        ?ScreenMessages $screen,
    ): ResponseInterface {
        $workstation = $this->workstation($request);
        $cost = $this->usage->add($run, $model, $tokens, $provider);
        $this->meter->chargeTokens($provider, $model, [
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'cache_read_input_tokens' => $tokens['cache_read'],
            'cache_creation_input_tokens' => $tokens['cache_write'],
        ], $workstation->getWorkspace(), $workstation->getUser());

        $this->audit->record($workstation, 'agent.relay', 'agent_run', (string) $run->getId(), 'success', [
            'model' => $model,
            'input_tokens' => $tokens['input'],
            'output_tokens' => $tokens['output'],
            'cost_micro_usd' => $cost,
        ]);

        return $screen === null
            ? $this->passedOn($answer)
            : (new JsonResponse(json_decode($screen->answer((string) $answer->getBody())), StatusCode::OK))->withHeader('Cache-Control', 'no-store');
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
