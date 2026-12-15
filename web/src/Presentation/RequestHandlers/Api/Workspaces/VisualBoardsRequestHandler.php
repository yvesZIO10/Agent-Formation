<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Infrastructure\MediaStore;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * Workspace-wide persistent Visual Canvas Library API ("Bibliothèque de l'espace").
 * Complements per-document boards stored in `sop_meta.visual_boards` so users can
 * keep both document-scoped canvases and workspace-shared reusable visual boards.
 *
 * - GET /api/workspaces/{id}/visuals/boards
 * - PUT /api/workspaces/{id}/visuals/boards
 */
#[Route(path: '/[uuid:id]/visuals/boards', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/visuals/boards', method: RequestMethod::PUT)]
class VisualBoardsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    private const MAX_BOARDS = 24;
    private const MAX_JSON_BYTES = 1024 * 1024;

    public function __construct(
        private WorkspaceAccessControl $ac,
        private MediaStore $store,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $wsId = (string) $request->getAttribute('id');
        $method = $request->getMethod();

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $wsId);

        $safeId = preg_replace('/[^a-f0-9-]/i', '', $workspace->getId()->getValue()->toString()) ?: 'default';
        $objectKey = "workspaces/{$safeId}/visual-boards.json";

        if ($method === RequestMethod::GET->value) {
            $boards = $this->loadBoards($objectKey, $safeId);
            return new JsonResponse(['data' => ['boards' => $boards]]);
        }

        $raw = json_decode((string) json_encode($request->getParsedBody() ?? []), true);
        if (!is_array($raw) || !is_array($raw['boards'] ?? null)) {
            throw new HttpException(
                message: 'Format des canevas visuels invalide.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_visual_boards',
            );
        }

        $boards = self::sanitizeBoards($raw['boards']);
        $encoded = json_encode(['boards' => $boards], JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_JSON_BYTES) {
            throw new HttpException(
                message: 'La bibliothèque de canevas dépasse la taille maximale autorisée.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'visual_boards_too_large',
            );
        }

        $this->saveBoards($objectKey, $safeId, $encoded);

        return new JsonResponse(['data' => ['boards' => $boards]]);
    }

    /**
     * @param list<mixed> $rawBoards
     * @return list<array<string, mixed>>
     */
    public static function sanitizeBoards(array $rawBoards): array
    {
        $out = [];
        foreach (array_slice($rawBoards, 0, self::MAX_BOARDS) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id' => mb_substr($id, 0, 64),
                'name' => mb_substr(trim((string) ($item['name'] ?? 'Canevas')), 0, 120) ?: 'Canevas',
                'scope' => ($item['scope'] ?? 'workspace') === 'document' ? 'document' : 'workspace',
                'contentMarkdown' => mb_substr((string) ($item['contentMarkdown'] ?? ''), 0, 180000),
                'sourceText' => mb_substr((string) ($item['sourceText'] ?? ''), 0, 6000),
                'aspectRatio' => in_array($item['aspectRatio'] ?? '16:9', ['16:9', '4:3', '1:1'], true)
                    ? (string) $item['aspectRatio']
                    : '16:9',
                'background' => is_string($item['background'] ?? null) ? mb_substr($item['background'], 0, 32) : '#ffffff',
                'spec' => is_array($item['spec'] ?? null) ? $item['spec'] : null,
                'elements' => is_array($item['elements'] ?? null) ? array_slice($item['elements'], 0, 160) : [],
                'dirtyLayout' => (bool) ($item['dirtyLayout'] ?? false),
                'updatedAt' => is_numeric($item['updatedAt'] ?? null) ? (int) $item['updatedAt'] : (int) (microtime(true) * 1000),
            ];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function loadBoards(string $objectKey, string $safeId): array
    {
        $raw = null;
        try {
            if ($this->store->isConfigured() && $this->store->size($objectKey) !== null) {
                $raw = $this->store->read($objectKey);
            }
        } catch (Throwable) {
            $raw = null;
        }

        if ($raw === null) {
            $local = $this->localPath($safeId);
            if (is_file($local)) {
                $content = @file_get_contents($local);
                if (is_string($content)) {
                    $raw = $content;
                }
            }
        }

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !is_array($decoded['boards'] ?? null)) {
            return [];
        }

        return self::sanitizeBoards($decoded['boards']);
    }

    private function saveBoards(string $objectKey, string $safeId, string $encoded): void
    {
        $savedRemote = false;
        try {
            if ($this->store->isConfigured()) {
                $this->store->put($objectKey, $encoded, 'application/json');
                $savedRemote = true;
            }
        } catch (Throwable) {
            $savedRemote = false;
        }

        if (!$savedRemote) {
            $local = $this->localPath($safeId);
            $dir = dirname($local);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($local, $encoded);
        }
    }

    private function localPath(string $safeId): string
    {
        return dirname(__DIR__, 5) . "/var/private/visual-boards/{$safeId}.json";
    }
}
