<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The threads of the signed-in creator (with full-text search & pagination), and a new one. */
#[Route(path: '/[uuid:id]/conversations', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/conversations', method: RequestMethod::POST)]
class ConversationsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $user = $this->user($request);

        if ($request->getMethod() === RequestMethod::GET->value) {
            $query = $request->getQueryParams();
            $search = trim((string) ($query['q'] ?? ''));
            $limit = max(1, min(200, (int) ($query['limit'] ?? 60)));
            $offset = max(0, (int) ($query['offset'] ?? 0));

            if ($search !== '') {
                return $this->search($workspace->getId()->getValue()->getBytes(), $user->getId()->getValue()->getBytes(), $search, $limit);
            }

            $repo = $this->em->getRepository(ConversationEntity::class);
            $threads = $repo->findBy(
                ['workspace' => $workspace, 'owner' => $user, 'delegatedBy' => null],
                ['pinnedAt' => 'DESC', 'updatedAt' => 'DESC'],
                $limit + 1,
                $offset,
            );
            $hasMore = count($threads) > $limit;
            if ($hasMore) {
                $threads = array_slice($threads, 0, $limit);
            }

            return new JsonResponse([
                'data' => array_map(
                    static fn(ConversationEntity $c): array => ConversationResource::summary($c),
                    $threads,
                ),
                'has_more' => $hasMore,
                'next_offset' => $hasMore ? $offset + $limit : null,
            ]);
        }

        $this->validator->validateRequest($request, [
            'title' => 'nullable|string|max:200',
            'folder_id' => 'nullable|uuid',
            'model' => 'nullable|string|max:120',
            'effort' => 'nullable|string|max:20',
            'creation_mode' => 'nullable|string|max:32',
            'execution_target' => 'nullable|string|in:workstation,cloud',
            'aspect_ratio' => 'nullable|string|in:16:9,1:1,9:16',
            'target_duration_s' => 'nullable|integer|min:5|max:600',
            'film_quality' => 'nullable|string|in:standard,advanced',
        ]);
        $body = (array) ($request->getParsedBody() ?? []);
        $conversation = new ConversationEntity($workspace, $user, is_string($body['title'] ?? null) ? $body['title'] : '');
        if (is_string($body['folder_id'] ?? null) && trim($body['folder_id']) !== '') {
            $conversation->moveTo($this->folder($this->em, $request, $workspace, trim($body['folder_id']), 'folder_id'));
        }
        if (is_string($body['model'] ?? null) && trim($body['model']) !== '') {
            $conversation->useModel(trim($body['model']));
        }
        if (is_string($body['effort'] ?? null) && trim($body['effort']) !== '') {
            $conversation->useEffort(trim($body['effort']));
        }
        if (is_string($body['creation_mode'] ?? null) && trim($body['creation_mode']) !== '') {
            $conversation->useCreationMode(trim($body['creation_mode']));
        }
        if (is_string($body['execution_target'] ?? null) && trim($body['execution_target']) !== '') {
            $conversation->useExecutionTarget(trim($body['execution_target']));
        }
        if (is_string($body['aspect_ratio'] ?? null) && trim($body['aspect_ratio']) !== '') {
            $conversation->useAspectRatio(trim($body['aspect_ratio']));
        }
        if (isset($body['target_duration_s']) && is_numeric($body['target_duration_s'])) {
            $conversation->useTargetDurationS((int) $body['target_duration_s']);
        }
        if (is_string($body['film_quality'] ?? null)) {
            $conversation->useFilmQuality($body['film_quality']);
        }
        $this->em->persist($conversation);

        return new JsonResponse(ConversationResource::summary($conversation), StatusCode::CREATED);
    }

    private function search(string $wsBytes, string $ownerBytes, string $search, int $limit): JsonResponse
    {
        $like = '%' . mb_strtolower(str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search)) . '%';
        $db = $this->em->getConnection();
        $rows = $db->fetchAllAssociative(
            "SELECT BIN_TO_UUID(c.id) AS id, c.title, c.model, c.effort,
                    IF(c.folder_id IS NULL, NULL, BIN_TO_UUID(c.folder_id)) AS folder_id,
                    c.pinned_at IS NOT NULL AS pinned,
                    c.created_at, c.updated_at,
                    (SELECT CAST(m.content AS CHAR) FROM conversation_message m
                     WHERE m.conversation_id = c.id AND m.role IN ('user','assistant')
                       AND LOWER(CAST(m.content AS CHAR)) LIKE ?
                     ORDER BY m.position DESC LIMIT 1) AS matched_content
             FROM conversation c
             WHERE c.workspace_id = ? AND c.owner_id = ? AND c.delegated_by_id IS NULL
               AND (LOWER(c.title) LIKE ? OR EXISTS (
                    SELECT 1 FROM conversation_message m2
                    WHERE m2.conversation_id = c.id AND m2.role IN ('user','assistant')
                      AND LOWER(CAST(m2.content AS CHAR)) LIKE ?
               ))
             ORDER BY c.pinned_at DESC, c.updated_at DESC
             LIMIT " . min(40, $limit),
            [$like, $wsBytes, $ownerBytes, $like, $like],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
        );

        $data = array_map(static function (array $row) use ($search): array {
            $snippet = null;
            if (is_string($row['matched_content'] ?? null) && $row['matched_content'] !== '') {
                $blocks = json_decode($row['matched_content'], true);
                $plain = '';
                if (is_array($blocks)) {
                    foreach ($blocks as $b) {
                        if (($b['type'] ?? '') === 'text' && is_string($b['text'] ?? null)) {
                            $plain .= ' ' . $b['text'];
                        }
                    }
                }
                $plain = trim(preg_replace('/\s+/', ' ', $plain) ?? '');
                if ($plain !== '') {
                    $pos = mb_stripos($plain, $search);
                    $start = $pos !== false ? max(0, $pos - 45) : 0;
                    $snippet = ($start > 0 ? '…' : '') . mb_substr($plain, $start, 140) . (mb_strlen($plain) > $start + 140 ? '…' : '');
                }
            }

            return [
                'id' => (string) $row['id'],
                'title' => (string) $row['title'],
                'model' => $row['model'],
                'effort' => $row['effort'],
                'folder_id' => $row['folder_id'],
                'pinned' => (bool) $row['pinned'],
                'created_at' => (new \DateTimeImmutable((string) $row['created_at']))->format(\DateTimeInterface::ATOM),
                'updated_at' => (new \DateTimeImmutable((string) $row['updated_at']))->format(\DateTimeInterface::ATOM),
                'snippet' => $snippet,
            ];
        }, $rows);

        // The documents written in these conversations, by their title.
        $documents = $db->fetchAllAssociative(
            'SELECT BIN_TO_UUID(d.id) AS id, d.title, BIN_TO_UUID(d.conversation_id) AS conversation_id, c.title AS conversation
             FROM conversation_document d JOIN conversation c ON c.id = d.conversation_id
             WHERE c.workspace_id = ? AND c.owner_id = ? AND LOWER(d.title) LIKE ?
             ORDER BY d.updated_at DESC
             LIMIT 5',
            [$wsBytes, $ownerBytes, $like],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING],
        );

        return new JsonResponse(['data' => $data, 'documents' => $documents, 'has_more' => false, 'next_offset' => null]);
    }
}
