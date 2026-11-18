<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Assistant\Application\KnowledgeIndex;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * The index of the assistant of the learners, for the super-admin (lot 7, PR 1): where it stands, and the way to
 * rebuild it from MySQL (the vectors are kept: nothing is paid again).
 */
#[Route(path: '/knowledge', method: RequestMethod::GET)]
#[Route(path: '/knowledge/rebuild', method: RequestMethod::POST)]
class KnowledgeApi extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private KnowledgeIndex $index, private SecurityAuditTrail $audit)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === RequestMethod::POST->value) {
            try {
                $this->index->rebuild();
            } catch (RuntimeException $unreachable) {
                throw new HttpException(message: 'The search index cannot be reached.', statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'index_unavailable', previous: $unreachable);
            }
            /** @var UserEntity */
            $admin = $request->getAttribute(UserEntity::class);
            $this->audit->recordBestEffort('assistant.index.rebuilt', 'success', 'admin', (string) $admin->getId(), 'knowledge_index', null);
        }

        return new JsonResponse(['data' => $this->index->state()], headers: ['Cache-Control' => 'no-store']);
    }
}
