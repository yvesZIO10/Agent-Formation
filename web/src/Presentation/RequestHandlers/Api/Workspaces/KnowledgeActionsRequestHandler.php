<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\WorkspaceKnowledge;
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

/** Syncs URLs & pending RAG embeddings, and exposes live hybrid RAG search testing for companies. */
#[Route(path: '/[uuid:id]/knowledge/sync', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/search', method: RequestMethod::POST)]
class KnowledgeActionsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $user = $this->user($request);
        $body = (array) ($request->getParsedBody() ?? []);
        $path = $request->getUri()->getPath();

        try {
            if (str_ends_with($path, '/knowledge/sync')) {
                $itemId = is_string($body['item_id'] ?? null) && $body['item_id'] !== '' ? $body['item_id'] : null;

                return new JsonResponse(['data' => $this->knowledge->sync($workspace, $user, $itemId)]);
            }

            $q = (string) ($body['q'] ?? '');
            $limit = max(1, min(20, (int) ($body['limit'] ?? 8)));
            $filters = [
                'kind' => is_string($body['kind'] ?? null) ? $body['kind'] : null,
                'folder_id' => is_string($body['folder_id'] ?? null) ? $body['folder_id'] : null,
                'tag' => is_string($body['tag'] ?? null) ? $body['tag'] : null,
            ];
            if (array_key_exists('item_ids', $body) && is_array($body['item_ids'])) {
                $filters['item_ids'] = array_values(array_filter($body['item_ids'], 'is_string'));
            }
            $result = $this->knowledge->search($workspace, $q, $user, $filters, $limit);

            // A fusion rank is not a confidence score. Only label passages with supporting terms as matches.
            if (($body['verify_terms'] ?? false) === true) {
                $words = array_unique(\Assistant\Application\Words::of($q));
                $result['chunks'] = array_values(array_filter($result['chunks'], static function (array $hit) use ($words): bool {
                    $terms = \Assistant\Application\Words::of($hit['title'] . ' ' . $hit['excerpt']);
                    return count(array_intersect($words, $terms)) >= max(1, min(2, count($words)));
                }));
            }
            return new JsonResponse(['data' => $result]);
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
