<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Api\Missions;
use AgentWork\Application\MissionExcerpts;
use AgentWork\Domain\MissionException;
use Easy\Router\Attributes\Route;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route('/missions/excerpts/preview', RequestMethod::POST)]
final class MissionExcerptRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private MissionExcerpts $excerpts) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $input = $this->payload($request);
            return new JsonResponse($this->excerpts->preview($request->getAttribute(WorkspaceEntity::class), $request->getAttribute(UserEntity::class), $input), headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $e) { return new JsonResponse(['code' => $e->reason], StatusCode::from($e->httpStatus)); }
    }
}
