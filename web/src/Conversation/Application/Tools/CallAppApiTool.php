<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\AppApiPolicy;
use Conversation\Application\ConfirmedWhen;
use Conversation\Application\ConversationTool;
use Conversation\Application\ToolRefusal;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Server\DispatcherInterface;
use Easy\Http\Server\Exceptions\MethodNotAllowedExceptionInterface;
use Easy\Http\Server\Exceptions\RouteNotFoundExceptionInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Stream;
use Laminas\Diactoros\Uri;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Presentation\Jwt\UserJwt;
use Presentation\RequestHandlers\NotFoundRequestHandler;
use Presentation\ServerRequestHandler;
use Psr\Container\ContainerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;

/**
 * General application API tool (PR 5 — Claude Code autonomy with exact creator permissions).
 *
 * Dispatches in-process through the real PSR-7/PSR-15 ServerRequestHandler authenticated as the
 * creator (Bearer JWT + X-Workspace-Id) so every middleware, permission check, workspace scope,
 * validation rule and audit hook runs identically to a real user request.
 *
 * Server-side confirmation (ConfirmedWhen + AppApiPolicy) enforces a creator click on every
 * destructive, irreversible or outbound action (criterion 14).
 */
class CallAppApiTool implements ConversationTool, ConfirmedWhen
{
    private const MAX_RESPONSE_CHARS = 28000;

    public function __construct(
        private ContainerInterface $container,
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
    ) {
    }

    public function name(): string
    {
        return 'call_app_api';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Fait une action de l'application, avec exactement les droits du créateur : tout ce qu'aucun autre outil ne fait. Équipes, membres, invitations, apparence et couleurs, thème des guides, attestations, relances, suivi, bibliothèque (renommer, archiver, supprimer), marketplace, coupons, crédits et facturation, postes, catégories, notifications, compte, administration s'il est administrateur. "
                . "Prends le chemin exact dans list_app_endpoints. Une lecture ou un réglage qui se défait est immédiat ; ce qui ne se défait pas ou sort de l'entreprise (supprimer, publier, mettre en vente, inviter, envoyer, payer, rembourser) affiche une carte que le créateur valide.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'method' => [
                        'type' => 'string',
                        'enum' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
                        'description' => 'Méthode HTTP.',
                    ],
                    'path' => [
                        'type' => 'string',
                        'description' => 'Chemin de l\'API (ex. "/api/workspaces/{workspace}/teams", "/api/workspaces/{workspace}/appearance", "/api/billing/overview"). Le jeton {workspace} est remplacé automatiquement par l\'entreprise en cours.',
                    ],
                    'query' => [
                        'type' => 'object',
                        'description' => 'Paramètres de requête optionnels (ex. {"limit": 20, "status": "published"}).',
                    ],
                    'body' => [
                        'type' => 'object',
                        'description' => 'Corps JSON optionnel pour POST, PUT, PATCH ou DELETE.',
                    ],
                    'summary' => [
                        'type' => 'string',
                        'description' => 'Courte description en français (1 phrase) de l\'action demandée, affichée sur la carte si une confirmation est requise.',
                    ],
                ],
                'required' => ['method', 'path'],
            ],
        ];
    }

    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        $wsId = (string) $conversation->getWorkspace()->getId();
        $norm = AppApiPolicy::normalize(
            (string) ($input['method'] ?? ''),
            (string) ($input['path'] ?? ''),
            $wsId,
            is_array($input['query'] ?? null) ? $input['query'] : [],
        );
        // Refused at once by call(), rather than after a click that leads nowhere.
        if ($this->refusal($norm, $wsId) !== null) {
            return false;
        }

        $body = is_array($input['body'] ?? null) ? $input['body'] : [];
        $course = $this->findCourse($norm['path'], $conversation);
        $learningPath = $this->findLearningPath($norm['path'], $conversation);

        return AppApiPolicy::needsConfirmation($norm['method'], $norm['path'], $body, $course, $learningPath);
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $wsId = (string) $workspace->getId();
        $norm = AppApiPolicy::normalize(
            (string) ($input['method'] ?? ''),
            (string) ($input['path'] ?? ''),
            $wsId,
            is_array($input['query'] ?? null) ? $input['query'] : [],
        );
        if (($refusal = $this->refusal($norm, $wsId)) !== null) {
            throw $refusal;
        }
        $method = $norm['method'];
        $path = $norm['path'];
        $query = $norm['query'];

        $body = is_array($input['body'] ?? null) ? $input['body'] : null;
        $request = $this->buildRequest($method, $path, $query, $body, $user, $wsId);
        /** @var ServerRequestHandler $http */
        $http = $this->container->get(ServerRequestHandler::class);

        try {
            $response = $http->handle($request);
            $status = $response->getStatusCode();

            // Persist handler mutations on success (normally done by ResponsePersistenceFinalizer at end of HTTP request).
            if ($status < 400 && !in_array($method, ['GET', 'HEAD'], true) && !$this->em->getConnection()->isTransactionActive()) {
                $this->em->flush();
            }
        } finally {
            // Always reset global mode (e.g., if an admin called /admin/api/*) and restore strict workspace scope.
            $this->scope->reset();
            $this->scope->enter($workspace, $user);
        }

        $rawBody = (string) $response->getBody();
        $contentType = strtolower($response->getHeaderLine('Content-Type'));
        $parsed = $this->parseBody($rawBody, $contentType);

        if ($status >= 400) {
            $msg = $this->extractErrorMessage($status, $parsed, $rawBody);

            // What the creator reads on the card, then what the agent needs to correct itself.
            throw new ToolRefusal(match (true) {
                $status === 401, $status === 403 => 'Vous n’avez pas le droit de faire cette action.',
                $status === 404 => 'Cet élément n’existe plus.',
                $status === 409 => 'Cet élément a changé entre-temps.',
                $status === 429 => 'Trop de demandes d’un coup. Réessayez dans un moment.',
                $status < 500 => 'L’application a refusé cette action : une information manque ou n’est pas acceptée.',
                default => 'L’application n’a pas pu faire cette action. Réessayez dans un moment.',
            }, $msg);
        }

        return [
            'status' => $status,
            'method' => $method,
            'path' => str_replace($wsId, '{workspace}', $path),
            'data' => $parsed,
        ];
    }

    /**
     * Why this call cannot be made at all.
     *
     * @param array{method: string, path: string, query: array<string,mixed>, error: ?string} $norm
     */
    private function refusal(array $norm, string $wsId): ?ToolRefusal
    {
        $why = $norm['error'] ?? AppApiPolicy::blockReason($norm['method'], $norm['path'], $wsId);
        if ($why !== null) {
            return new ToolRefusal($why);
        }
        try {
            $handler = $this->container->get(DispatcherInterface::class)->dispatch(new ServerRequest([], [], $norm['path'], $norm['method']))->getRequestHandler();
        } catch (RouteNotFoundExceptionInterface | MethodNotAllowedExceptionInterface) {
            $handler = null;
        }

        return $handler === null || $handler instanceof NotFoundRequestHandler
            ? new ToolRefusal('Cette action n’existe pas dans l’application.', "Rien ne répond à {$norm['method']} " . str_replace($wsId, '{workspace}', $norm['path']) . ' : prends la méthode et le chemin exacts dans list_app_endpoints.')
            : null;
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $body
     */
    private function buildRequest(
        string $method,
        string $path,
        array $query,
        ?array $body,
        UserEntity $user,
        string $wsId,
    ): ServerRequest {
        $uriString = 'http://internal' . $path;
        if ($query !== []) {
            $uriString .= '?' . http_build_query($query);
        }
        $uri = new Uri($uriString);

        $stream = new Stream('php://temp', 'r+');
        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . (new UserJwt($user, 120))->getJwtString(),
            'X-Workspace-Id' => $wsId,
        ];
        if ($body !== null && $method !== 'GET' && $method !== 'HEAD') {
            $encoded = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $stream->write($encoded);
            $stream->rewind();
            $headers['Content-Type'] = 'application/json';
        }

        return new ServerRequest(
            serverParams: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path],
            uploadedFiles: [],
            uri: $uri,
            method: $method,
            body: $stream,
            headers: $headers,
            cookieParams: [],
            queryParams: $query,
        );
    }

    /** @return mixed */
    private function parseBody(string $raw, string $contentType): mixed
    {
        if ($raw === '') {
            return null;
        }
        if (str_contains($contentType, 'application/json') || str_starts_with(ltrim($raw), '{') || str_starts_with(ltrim($raw), '[')) {
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE);
                if (is_string($encoded) && strlen($encoded) > self::MAX_RESPONSE_CHARS) {
                    return [
                        'truncated' => true,
                        'total_bytes' => strlen($encoded),
                        'preview' => mb_strcut($encoded, 0, self::MAX_RESPONSE_CHARS) . '…',
                    ];
                }

                return $decoded;
            }
        }

        if (str_starts_with($contentType, 'text/') || str_contains($contentType, 'csv')) {
            if (strlen($raw) > self::MAX_RESPONSE_CHARS) {
                return [
                    'content_type' => $contentType,
                    'truncated' => true,
                    'text' => mb_strcut($raw, 0, self::MAX_RESPONSE_CHARS) . '…',
                ];
            }

            return ['content_type' => $contentType, 'text' => $raw];
        }

        return [
            'content_type' => $contentType !== '' ? $contentType : 'application/octet-stream',
            'bytes' => strlen($raw),
            'note' => 'Contenu binaire non affiché.',
        ];
    }

    private function extractErrorMessage(int $status, mixed $parsed, string $raw): string
    {
        if (is_array($parsed)) {
            $msg = $parsed['message'] ?? $parsed['error'] ?? null;
            if (is_string($msg) && trim($msg) !== '') {
                return "Erreur API ({$status}) : " . trim($msg);
            }
            if (is_array($parsed['errors'] ?? null) && $parsed['errors'] !== []) {
                $flat = json_encode($parsed['errors'], JSON_UNESCAPED_UNICODE);

                return "Erreur API ({$status}) : {$flat}";
            }
        }

        return match ($status) {
            401, 403 => "Accès refusé ({$status}) : vos droits actuels ne permettent pas cette action.",
            404 => "Ressource introuvable (404).",
            405 => "Méthode HTTP non autorisée pour ce chemin (405).",
            409 => "Conflit d'état (409).",
            422 => "Données invalides (422)" . ($raw !== '' ? ' : ' . mb_substr($raw, 0, 240) : '.'),
            default => "L'action a échoué (HTTP {$status}).",
        };
    }

    private function findCourse(string $path, ConversationEntity $conversation): ?CourseEntity
    {
        $courseId = AppApiPolicy::extractCourseId($path);
        if ($courseId === null) {
            return null;
        }
        $course = $this->em->find(CourseEntity::class, new Id($courseId));
        if (!$course instanceof CourseEntity || $course->getWorkspace() !== $conversation->getWorkspace()) {
            return null;
        }

        return $course;
    }

    private function findLearningPath(string $path, ConversationEntity $conversation): ?LearningPathEntity
    {
        $pathId = AppApiPolicy::extractLearningPathId($path);
        if ($pathId === null) {
            return null;
        }
        $lp = $this->em->find(LearningPathEntity::class, new Id($pathId));
        if (!$lp instanceof LearningPathEntity || $lp->getWorkspace() !== $conversation->getWorkspace()) {
            return null;
        }

        return $lp;
    }
}
