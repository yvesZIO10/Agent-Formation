<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Api\Missions;
use AgentWork\Application\MissionUploads;
use AgentWork\Domain\MissionException;
use Easy\Router\Attributes\Route;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface, UploadedFileInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
#[Route('/missions/uploads', RequestMethod::POST)]
final class MissionUploadRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private MissionUploads $uploads) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $key = $request->getHeaderLine('Idempotency-Key');
            if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }
            $file = $request->getUploadedFiles()['file'] ?? null;
            if (!$file instanceof UploadedFileInterface) { throw new MissionException('mission_upload_required', 422); }
            $result = $this->uploads->upload($request->getAttribute(WorkspaceEntity::class), $request->getAttribute(UserEntity::class), $file, $key);
            return new JsonResponse($result, headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $e) { return new JsonResponse(['code' => $e->reason], StatusCode::from($e->httpStatus)); }
    }
}
