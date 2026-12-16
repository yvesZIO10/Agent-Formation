<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\OrganizationRoles;
use Assistant\Application\WorkspaceKnowledge;
use Billing\Application\Services\PlanEntitlements;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * CRUD + ingestion routes for Knowledge Base items:
 * - POST /knowledge/text  -> create authored text/Markdown note
 * - POST /knowledge/url   -> crawl & index public web page
 * - POST /knowledge/files -> upload 1..N documents or visual/media assets
 * - GET/PATCH/DELETE /knowledge/items/{kid}
 */
#[Route(path: '/[uuid:id]/knowledge/text', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/url', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/files', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/items/[uuid:kid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/knowledge/items/[uuid:kid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/knowledge/items/[uuid:kid]', method: RequestMethod::DELETE)]
class KnowledgeItemsRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private WorkspaceKnowledge $knowledge,
        private OrganizationRoles $orgRoles,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $kid = $request->getAttribute('kid');

        if ($method === RequestMethod::GET->value) {
            $wsId = (string) $request->getAttribute('id');
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $wsId);
            $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_KNOWLEDGE_BASE);
            $wsRole = $this->ac->roleOf($user, $workspace)?->value ?? 'learner';
            $isCreator = in_array($wsRole, ['owner', 'admin', 'creator'], true);
            try {
                return new JsonResponse([
                    'data' => $this->knowledge->getItem($workspace, (string) $kid, $isCreator ? null : $user, $this->orgRoles),
                ]);
            } catch (RuntimeException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::FORBIDDEN);
            }
        }

        $workspace = $this->workspace($this->ac, $request);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_KNOWLEDGE_BASE);
        if ($method === RequestMethod::POST->value) {
            $this->entitlements?->assertWithinQuota(
                $workspace,
                PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP,
                $this->knowledge->countItems($workspace),
                'documents dans la Base de connaissances',
            );
        }

        try {
            if ($method === RequestMethod::POST->value && str_ends_with($path, '/knowledge/text')) {
                $body = (array) ($request->getParsedBody() ?? []);
                $item = $this->knowledge->createText(
                    $workspace,
                    $user,
                    (string) ($body['title'] ?? ''),
                    (string) ($body['content'] ?? ''),
                    is_string($body['folder_id'] ?? null) ? $body['folder_id'] : null,
                    is_string($body['description'] ?? null) ? $body['description'] : null,
                    is_array($body['tags'] ?? null) ? $body['tags'] : [],
                    (bool) ($body['pinned'] ?? false),
                );

                return new JsonResponse(['data' => $item], StatusCode::CREATED);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/knowledge/url')) {
                $body = (array) ($request->getParsedBody() ?? []);
                $item = $this->knowledge->createFromUrl(
                    $workspace,
                    $user,
                    (string) ($body['url'] ?? ''),
                    is_string($body['title'] ?? null) ? $body['title'] : null,
                    is_string($body['folder_id'] ?? null) ? $body['folder_id'] : null,
                    is_string($body['description'] ?? null) ? $body['description'] : null,
                    is_array($body['tags'] ?? null) ? $body['tags'] : [],
                );

                return new JsonResponse(['data' => $item], StatusCode::CREATED);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/knowledge/files')) {
                $body = (array) ($request->getParsedBody() ?? []);
                $folderId = is_string($body['folder_id'] ?? null) && $body['folder_id'] !== '' ? $body['folder_id'] : null;
                $title = is_string($body['title'] ?? null) && trim($body['title']) !== '' ? $body['title'] : null;
                $description = is_string($body['description'] ?? null) && trim($body['description']) !== '' ? $body['description'] : null;
                $rawTags = $body['tags'] ?? [];
                if (is_string($rawTags)) {
                    $decoded = json_decode($rawTags, true);
                    $tags = is_array($decoded) ? $decoded : array_filter(array_map('trim', explode(',', $rawTags)));
                } else {
                    $tags = is_array($rawTags) ? $rawTags : [];
                }

                $files = self::collectFiles($request->getUploadedFiles());
                if ($files === []) {
                    throw new RuntimeException('Aucun fichier reçu.');
                }
                $created = [];
                foreach ($files as $idx => $uploaded) {
                    $created[] = $this->knowledge->uploadFile(
                        $workspace,
                        $user,
                        $uploaded,
                        $folderId,
                        count($files) === 1 ? $title : null,
                        $description,
                        $tags,
                    );
                    if ($idx >= 19) {
                        break;
                    }
                }

                return new JsonResponse(['data' => $created], StatusCode::CREATED);
            }

            if ($method === RequestMethod::PATCH->value) {
                $body = (array) ($request->getParsedBody() ?? []);

                return new JsonResponse(['data' => $this->knowledge->updateItem($workspace, (string) $kid, $body)]);
            }

            $this->knowledge->deleteItem($workspace, (string) $kid);

            return new EmptyResponse();
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * Flattens `files`, `files[]`, or `file` multipart entries into a clean list of UploadedFileInterface.
     *
     * @param array<string,mixed> $uploaded
     * @return list<UploadedFileInterface>
     */
    private static function collectFiles(array $uploaded): array
    {
        $out = [];
        $walk = static function (mixed $node) use (&$walk, &$out): void {
            if ($node instanceof UploadedFileInterface) {
                $out[] = $node;
                return;
            }
            if (is_array($node)) {
                foreach ($node as $child) {
                    $walk($child);
                }
            }
        };
        $walk($uploaded);

        return $out;
    }
}
