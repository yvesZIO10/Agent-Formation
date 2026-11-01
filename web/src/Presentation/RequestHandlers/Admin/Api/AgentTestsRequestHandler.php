<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use AgentWork\Application\AgentTests;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** Le banc d'essai d'un Agent, dans sa fiche : estimer, lancer, relire les essais. */
#[Route('/agents/[uuid:id]/tests', RequestMethod::GET)]
#[Route('/agents/[uuid:id]/tests', RequestMethod::POST)]
#[Route('/agents/[uuid:id]/tests/estimate', RequestMethod::POST)]
final class AgentTestsRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private AgentTests $tests) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $user = $request->getAttribute(UserEntity::class);
            if (!$user instanceof UserEntity) { throw new MissionException('authentication_required', 401); }
            $agentId = (string) $request->getAttribute('id');
            if ($request->getMethod() === 'GET') {
                return new JsonResponse(['data' => $this->tests->history($user, $agentId)], headers: ['Cache-Control' => 'private, no-store']);
            }
            // Les essais sont lancés dans l'espace où se trouve l'admin, et prélevés sur lui.
            $workspace = $request->getAttribute(WorkspaceEntity::class) ?? $user->getCurrentWorkspace();
            if (!$workspace instanceof WorkspaceEntity) { throw new MissionException('workspace_required', 422); }
            $input = json_decode((string) $request->getBody(), true);
            $input = is_array($input) ? $input : [];
            $prompt = (string) ($input['prompt'] ?? '');
            $mode = (string) ($input['mode'] ?? 'ponctuel');
            if (str_ends_with($request->getUri()->getPath(), '/estimate')) {
                return new JsonResponse($this->tests->estimate($user, $agentId, $prompt, $mode, $workspace));
            }
            $key = trim($request->getHeaderLine('Idempotency-Key'));
            if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }

            return new JsonResponse($this->tests->launch($user, $workspace, $agentId, $prompt, $mode, $key));
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason, 'message' => $error->reason], StatusCode::from($error->httpStatus));
        }
    }
}
