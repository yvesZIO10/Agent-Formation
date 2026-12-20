<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\VisualGeneratorService;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Transversal Napkin-style visual generation endpoint usable from:
 * - TipTap documents (SOP Studio, Conversation Canvas)
 * - 16:9 Presentations (Slides Studio)
 * - AI Chat
 *
 * POST /api/workspaces/{id}/visuals/generate
 */
#[Route(path: '/[uuid:id]/visuals/generate', method: RequestMethod::POST)]
class GenerateVisualRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private VisualGeneratorService $generator,
        private Credits $credits,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $workspace = $this->workspace($this->ac, $request);
        $this->ensureSubscribed($workspace);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_MEDIA_GENERATION);
        $this->credits->assertCanConsume($workspace, null, $user->getId());

        $body = json_decode((string) json_encode($request->getParsedBody() ?? []), true);
        if (!is_array($body)) {
            $body = [];
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        try {
            $spec = $this->generator->generate($workspace, $body);
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_visual_request',
            );
        }

        return new JsonResponse(['data' => $spec]);
    }
}
