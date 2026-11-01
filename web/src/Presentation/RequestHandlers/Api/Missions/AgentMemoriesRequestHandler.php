<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Api\Missions;
use AgentWork\Application\AgentMemories;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
#[Route('/missions/memories', RequestMethod::GET)]
#[Route('/missions/memories', RequestMethod::POST)]
#[Route('/missions/memories/[uuid:memoryId]', RequestMethod::POST)]
#[Route('/missions/memories/[uuid:memoryId]/[contents|export|versions|version:memoryAction]', RequestMethod::GET)]
final class AgentMemoriesRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AgentMemories $memories) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $workspace = $request->getAttribute(WorkspaceEntity::class); $user = $request->getAttribute(UserEntity::class);
            if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) { throw new MissionException('authentication_required', 401); }
            $id = $request->getAttribute('memoryId');
            if ($request->getMethod() === 'GET') {
                $result = $id ? $this->memories->read($id, $workspace, $user, $request->getAttribute('memoryAction'), $request->getQueryParams()) : ['data' => $this->memories->visible($workspace, $user), 'provider' => $this->memories->availability()];
            } else {
                $key = $request->getHeaderLine('Idempotency-Key');
                if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }
                $input = json_decode(json_encode($request->getParsedBody()), true) ?? [];
                $result = $id ? $this->memories->change($id, $workspace, $user, $input, $key) : $this->memories->create($workspace, $user, $input, $key);
            }
            return new JsonResponse($result, headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $e) { return new JsonResponse(['code' => $e->reason, 'message' => $e->reason], StatusCode::from($e->httpStatus)); }
    }
}
