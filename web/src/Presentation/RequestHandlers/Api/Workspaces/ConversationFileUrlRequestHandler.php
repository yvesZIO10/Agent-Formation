<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\PlanEntitlements;
use Conversation\Application\ConversationTurns;
use Conversation\Infrastructure\VideoUrlImporter;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Imports a remote video URL into a creator chat conversation:
 * - Case 1: direct MP4/MOV/WebM/MKV & cloud share links (Google Drive, SharePoint/OneDrive, Dropbox, Loom)
 * - Case 2: YouTube / Vimeo full import (`strategy = 'download' | 'auto'`, best-effort via yt-dlp)
 * - Case 3: YouTube / Vimeo / Loom chaptered embed (`strategy = 'embed_chapters'`, zero download)
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/files/url', method: RequestMethod::POST)]
class ConversationFileUrlRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private VideoUrlImporter $importer,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_CHROME_CAPTURE);

        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($body) ? $body : [];

        $url = is_string($payload['url'] ?? null) ? trim($payload['url']) : '';
        if ($url === '') {
            throw new ValidationException('Veuillez indiquer le lien HTTPS de la vidéo.', 'url');
        }

        $strategy = is_string($payload['strategy'] ?? null) ? trim($payload['strategy']) : VideoUrlImporter::STRATEGY_AUTO;
        if (!in_array($strategy, VideoUrlImporter::STRATEGIES, true)) {
            $strategy = VideoUrlImporter::STRATEGY_AUTO;
        }

        try {
            $result = $this->importer->importToConversation($conversation, $url, $strategy);
        } catch (RuntimeException $e) {
            throw new UnprocessableEntityException($e->getMessage(), previous: $e);
        }

        return new JsonResponse([
            'file' => ConversationTurns::fileView($result['attachment']) + [
                'mode' => $result['mode'],
                'source' => $result['source'],
                'embed' => $result['embed'],
                'thumbnail_url' => $result['thumbnail_url'],
                'chapters_count' => count($result['chapters']),
                'has_transcript' => $result['has_transcript'],
            ],
            'mode' => $result['mode'],
            'source' => $result['source'],
            'fallback_used' => $result['fallback_used'],
            'fallback_reason' => $result['fallback_reason'],
            'title' => $result['title'],
            'embed' => $result['embed'],
            'chapters' => $result['chapters'],
            'has_transcript' => $result['has_transcript'],
            'duration_s' => $result['duration_s'],
            'thumbnail_url' => $result['thumbnail_url'],
            'message' => $result['message'],
        ], StatusCode::CREATED);
    }
}
