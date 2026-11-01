<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Api\Missions;
use AgentWork\Application\MissionPrivacyReviews;
use AgentWork\Domain\MissionException;
use Easy\Router\Attributes\Route;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
#[Route('/missions/privacy', RequestMethod::GET)]
#[Route('/missions/privacy', RequestMethod::POST)]
#[Route('/missions/privacy/[uuid:documentId]/file', RequestMethod::GET)]
final class MissionPrivacyRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private MissionPrivacyReviews $reviews, private \File\Infrastructure\FileService $files) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $workspace = $request->getAttribute(WorkspaceEntity::class); $user = $request->getAttribute(UserEntity::class);
            if ($id = $request->getAttribute('documentId')) {
                $document = $this->reviews->documentForReview($workspace, $user, $id, (string) ($request->getQueryParams()['fingerprint'] ?? ''));
                return new \Presentation\Response\PrivateFileResponse($this->files->getFileStream($document->getAttachment()), $document->getTitle()->value, false);
            }
            if ($request->getMethod() === 'GET') { $data = ['data' => $this->reviews->list($workspace, $user), 'replacements' => $this->reviews->replacements($workspace, $user)]; }
            else {
                $key = $request->getHeaderLine('Idempotency-Key');
                if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }
                $data = $this->reviews->opinion($workspace, $user, json_decode(json_encode($request->getParsedBody()), true) ?? [], $key);
            }
            return new JsonResponse($data, headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $e) { return new JsonResponse(['code' => $e->reason], StatusCode::from($e->httpStatus)); }
    }
}
