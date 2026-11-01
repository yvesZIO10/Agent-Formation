<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Ai;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Services\BrainstormConversationList;
use Presentation\Services\BrainstormFeatureGate;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Past brainstorm threads for one module.
 *
 * « Nouveau fil » detaches a thread from the module's ExternalId rather than
 * deleting it, so without this list those conversations would only be
 * reachable from the library — far from the panel that produced them.
 */
#[Route(path: '/brainstorm', method: RequestMethod::GET)]
class ListBrainstormsRequestHandler extends ConversationApi
{
    /** The panel shows a short list, not a full history page. */
    private const LIMIT = 15;

    public function __construct(
        private BrainstormConversationList $conversations,
        private BrainstormFeatureGate $feature,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $this->feature->assertEnabled($workspace);

        $module = trim((string) ($request->getQueryParams()['module'] ?? ''));

        if ($module === '') {
            throw new ValidationException('Missing brainstorm module.', 'module');
        }

        return new JsonResponse(['data' => $this->conversations->forModule(
            $workspace,
            $user,
            $module,
            self::LIMIT,
        )]);
    }
}
