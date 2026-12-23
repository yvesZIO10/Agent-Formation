<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Infrastructure\MediaStore;
use Assistant\Application\SopStudio;
use Assistant\Application\WorkspaceKnowledge;
use Assistant\Infrastructure\DocumentRefused;
use Billing\Application\Services\LiveVoices;
use Billing\Application\Services\PlanEntitlements;
use Conversation\Infrastructure\LiveSessions;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Http\Message\CallbackStream;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Complete API surface for the SOP Process Studio inside the Enterprise Knowledge Base:
 * - GET  /[uuid:id]/knowledge/captures/[*:capture]
 * - GET  /[uuid:id]/knowledge/sop/templates
 * - POST /[uuid:id]/knowledge/sop
 * - GET  /[uuid:id]/knowledge/sop/[uuid:kid]
 * - PATCH /[uuid:id]/knowledge/sop/[uuid:kid]
 * - DELETE /[uuid:id]/knowledge/sop/[uuid:kid]
 * - GET  /[uuid:id]/knowledge/sop/[uuid:kid]/sync
 * - PUT  /[uuid:id]/knowledge/sop/[uuid:kid]/access
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/publish
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/versions/[i:ver]/restore
 * - GET  /[uuid:id]/knowledge/sop/[uuid:kid]/pdf
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/import
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/interview
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/interview/stream
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/confirm-action
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/voice/session
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/voice/tools
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/voice/items
 */
#[Route(path: '/[uuid:id]/knowledge/captures/[*:capture]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/knowledge/sop/templates', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/knowledge/sop/templates', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/templates/[uuid:tid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/knowledge/sop', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/sync', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/access', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/publish', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/versions/[i:ver]/restore', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/pdf', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/import', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/interview', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/interview/stream', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/confirm-action', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/assist', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/comments', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/comments', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/comments/[uuid:cid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/comments/[uuid:cid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/voice/session', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/voice/tools', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/voice/items', method: RequestMethod::POST)]
class KnowledgeSopRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private SopStudio $sop,
        private LiveSessions $live,
        private MediaStore $store,
        private LiveVoices $voices,
        private ?PlanEntitlements $entitlements = null,
        private ?WorkspaceKnowledge $knowledge = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $wsId = (string) $request->getAttribute('id');
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $wsId);
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_KNOWLEDGE_BASE);
        if ($request->getMethod() === RequestMethod::POST->value && str_ends_with($request->getUri()->getPath(), '/knowledge/sop')) {
            $this->entitlements?->assertWithinQuota(
                $workspace,
                PlanEntitlements::QUOTA_KNOWLEDGE_DOCS_CAP,
                $this->knowledge?->countItems($workspace) ?? 0,
                'documents dans la Base de connaissances',
            );
        }
        $wsRole = $this->ac->roleOf($user, $workspace)?->value ?? 'learner';
        $isCreator = in_array($wsRole, ['owner', 'admin', 'creator'], true);
        $requireCreator = static function () use ($isCreator): void {
            if (!$isCreator) {
                throw new HttpException(
                    message: 'Action réservée aux créateurs et administrateurs.',
                    statusCode: StatusCode::FORBIDDEN,
                );
            }
        };

        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $kid = (string) ($request->getAttribute('kid') ?? '');
        $body = json_decode(json_encode($request->getParsedBody() ?? []), true);
        if (!is_array($body)) {
            $body = [];
        }

        try {
            $capture = (string) ($request->getAttribute('capture') ?? '');
            if ($method === RequestMethod::GET->value && $capture !== '') {
                return $this->serveCapture($workspace, $user, $capture, $isCreator);
            }

            if ($method === RequestMethod::GET->value && str_ends_with($path, '/knowledge/sop/templates')) {
                $requireCreator();

                return new JsonResponse(['data' => $this->sop->listWorkspaceTemplates($workspace)]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/knowledge/sop/templates')) {
                $requireCreator();
                $created = $this->sop->createCustomTemplate($workspace, $user, $body);

                return new JsonResponse(['data' => $created], StatusCode::CREATED);
            }

            $tid = (string) ($request->getAttribute('tid') ?? '');
            if ($method === RequestMethod::DELETE->value && $tid !== '' && str_contains($path, '/knowledge/sop/templates/')) {
                $requireCreator();
                $this->sop->deleteCustomTemplate($workspace, $user, $tid, $wsRole);

                return new JsonResponse(['data' => ['deleted' => true]]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/knowledge/sop')) {
                $requireCreator();
                $created = $this->sop->create($workspace, $user, $body);
                $created['my_access'] = 'manage';

                return new JsonResponse(['data' => $created], StatusCode::CREATED);
            }

            // Granular per-SOP organization access check (`manage` > `edit` > `read` > `none`)
            $access = $this->sop->accessFor($workspace, $user, $kid, $wsRole);
            if ($access === 'none') {
                throw new HttpException(message: 'Vous n’avez pas accès à ce process SOP.', statusCode: StatusCode::FORBIDDEN);
            }

            $requireEdit = static function () use ($access): void {
                if (!in_array($access, ['edit', 'manage'], true)) {
                    throw new HttpException(message: 'Accès en lecture seule sur ce process SOP.', statusCode: StatusCode::FORBIDDEN);
                }
            };
            $requireManage = static function () use ($access): void {
                if ($access !== 'manage') {
                    throw new HttpException(message: 'Seuls les gestionnaires de ce SOP peuvent effectuer cette action.', statusCode: StatusCode::FORBIDDEN);
                }
            };

            if ($method === RequestMethod::GET->value && str_ends_with($path, '/sync')) {
                $q = $request->getQueryParams();
                $sinceRev = isset($q['since_rev']) && is_numeric($q['since_rev']) ? (int) $q['since_rev'] : 0;
                $mode = ($q['mode'] ?? 'read') === 'edit' && in_array($access, ['edit', 'manage'], true) ? 'edit' : 'read';
                $synced = $this->sop->sync($workspace, $user, $kid, $sinceRev, $mode, $isCreator, $access);
                $synced['my_access'] = $access;
                if (isset($synced['sop']) && is_array($synced['sop'])) {
                    $synced['sop']['my_access'] = $access;
                }

                return new JsonResponse(['data' => $synced]);
            }

            if ($method === RequestMethod::PUT->value && str_ends_with($path, '/access')) {
                $requireCreator();
                $requireManage();
                $rules = is_array($body['rules'] ?? null) ? $body['rules'] : [];

                return new JsonResponse(['data' => $this->sop->updateAccess($workspace, $kid, $rules)]);
            }

            if ($method === RequestMethod::GET->value && str_ends_with($path, '/pdf')) {
                $q = $request->getQueryParams();
                $ver = isset($q['version']) && is_numeric($q['version']) ? (int) $q['version'] : null;
                $pdf = $this->sop->exportPdf($workspace, $kid, $ver, publishedOnly: !$isCreator && $access === 'read');
                $stream = new Stream('php://temp', 'wb+');
                $stream->write($pdf['bytes']);
                $stream->rewind();

                return new Response($stream, StatusCode::OK, [
                    'Content-Type' => 'application/pdf',
                    'Content-Disposition' => 'attachment; filename="' . $pdf['filename'] . '"',
                    'Cache-Control' => 'no-store, private',
                    'X-Content-Type-Options' => 'nosniff',
                ]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/import')) {
                $requireCreator();
                $requireEdit();
                $file = $request->getUploadedFiles()['file'] ?? null;
                if (!$file instanceof UploadedFileInterface) {
                    throw new RuntimeException('Aucun fichier reçu.');
                }
                try {
                    return new JsonResponse(['data' => $this->sop->importDocument($workspace, $user, $kid, $file)]);
                } catch (DocumentRefused $e) {
                    throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: $e->reason);
                }
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/publish')) {
                $requireCreator();
                $requireManage();
                $changelog = is_string($body['changelog'] ?? null) ? $body['changelog'] : null;
                $source = is_string($body['source'] ?? null) ? $body['source'] : 'manual';
                $res = $this->sop->publish($workspace, $user, $kid, $changelog, $source);
                $res['my_access'] = $access;

                return new JsonResponse(['data' => $res]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/restore')) {
                $requireCreator();
                $requireManage();
                $ver = (int) ($request->getAttribute('ver') ?? 0);
                $publish = (bool) ($body['publish'] ?? false);
                $res = $this->sop->restoreVersion($workspace, $user, $kid, $ver, $publish);
                $res['my_access'] = $access;

                return new JsonResponse(['data' => $res]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/interview/stream')) {
                $requireCreator();
                $requireEdit();
                $message = trim((string) ($body['message'] ?? ''));
                if ($message === '') {
                    throw new RuntimeException('Le message ne peut pas être vide.');
                }
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                }

                return (new Response())
                    ->withHeader('Content-Type', 'text/event-stream; charset=utf-8')
                    ->withHeader('Cache-Control', 'no-store')
                    ->withHeader('X-Accel-Buffering', 'no')
                    ->withBody(new CallbackStream(fn() => $this->streamInterview($workspace, $user, $kid, $message, $access)));
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/confirm-action')) {
                $requireCreator();
                $requireEdit();
                $toolName = trim((string) ($body['name'] ?? $body['tool'] ?? ''));
                $input = is_array($body['input'] ?? null) ? $body['input'] : [];
                $confirmed = (bool) ($body['confirmed'] ?? false);
                $res = $this->sop->confirmAction($workspace, $user, $kid, $toolName, $input, $confirmed);
                if (isset($res['sop']) && is_array($res['sop'])) {
                    $res['sop']['my_access'] = $access;
                }

                return new JsonResponse(['data' => $res]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/interview')) {
                $requireCreator();
                $requireEdit();
                $message = (string) ($body['message'] ?? '');
                $res = $this->sop->interviewTurn($workspace, $user, $kid, $message);
                if (isset($res['sop']) && is_array($res['sop'])) {
                    $res['sop']['my_access'] = $access;
                }

                return new JsonResponse(['data' => $res]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/assist')) {
                $requireCreator();
                $requireEdit();
                $text = $this->sop->assistSelection($workspace, $kid, $body);

                return new JsonResponse(['data' => ['text' => $text]]);
            }

            // Who only reads does not see the discussions about a draft.
            $reader = !$isCreator && $access === 'read' ? $user : null;
            if ($method === RequestMethod::GET->value && str_ends_with($path, '/comments')) {
                return new JsonResponse(['data' => $this->sop->listComments($workspace, $kid, $reader)]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/comments')) {
                $res = $this->sop->createComment($workspace, $user, $kid, $body);
                $res['comments'] = $this->sop->listComments($workspace, $kid, $reader);

                return new JsonResponse(['data' => $res], StatusCode::CREATED);
            }

            $cid = (string) ($request->getAttribute('cid') ?? '');
            if ($cid !== '' && str_contains($path, '/comments/')) {
                if ($method === RequestMethod::PATCH->value) {
                    $res = $this->sop->updateComment($workspace, $user, $kid, $cid, $body, $access);
                    $res['comments'] = $this->sop->listComments($workspace, $kid, $reader);

                    return new JsonResponse(['data' => $res]);
                }
                if ($method === RequestMethod::DELETE->value) {
                    $res = $this->sop->deleteComment($workspace, $user, $kid, $cid, $access);
                    $res['comments'] = $this->sop->listComments($workspace, $kid, $reader);

                    return new JsonResponse(['data' => $res]);
                }
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/voice/session')) {
                $requireCreator();
                $requireEdit();
                $this->voices->assertCanOpen($workspace, $user);
                $sdp = trim((string) ($body['sdp'] ?? ''));
                $google = $this->live->usesSocket('sop');
                // Without an offer the browser asks who speaks: Google opens at once, OpenAI waits for its WebRTC offer.
                if ($sdp === '' && !$google) {
                    return new JsonResponse(['transport' => 'webrtc']);
                }
                $state = $this->sop->get($workspace, $kid);

                $session = $google ? $this->live->openSopGoogle($state) : $this->live->openSopInterview($state, $sdp);
                $session['voice_id'] = $this->voices->open($workspace, $user, LiveSessions::meteredModel($session), call: $session['call'] ?? null);

                return new JsonResponse(LiveSessions::toClientPayload($session));
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/voice/tools')) {
                $requireCreator();
                $requireEdit();
                $callId = (string) ($body['call_id'] ?? '');
                $name = (string) ($body['name'] ?? '');
                $rawArgs = is_string($body['arguments'] ?? null) ? $body['arguments'] : '{}';
                $input = json_decode(trim($rawArgs) ?: '{}', true);
                if (!is_array($input)) {
                    $input = [];
                }

                $exec = $this->sop->executeTool($workspace, $user, $kid, $name, $input);
                if (isset($exec['sop']) && is_array($exec['sop'])) {
                    $exec['sop']['my_access'] = $access;
                }

                return new JsonResponse([
                    'message_id' => null,
                    'tool_call' => [
                        'tool_call_id' => $callId,
                        'name' => $name,
                        'status' => 'done',
                        'result' => [
                            'summary' => $exec['summary'],
                            'changed_sections' => $exec['changed_sections'],
                            'slide' => $exec['result']['slide'] ?? null,
                            'sop' => $exec['sop'],
                        ],
                    ],
                    'output' => json_encode($exec['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/voice/items')) {
                $requireCreator();
                $requireEdit();
                $role = ($body['role'] ?? '') === 'user' ? 'user' : 'assistant';
                $text = trim((string) ($body['text'] ?? ''));
                if ($text !== '') {
                    $this->sop->appendMessage($workspace, $kid, $role, $text, null, $role === 'user' ? $user : null);
                }

                return new JsonResponse(['message_id' => Uuid::uuid7()->toString()]);
            }

            if ($method === RequestMethod::DELETE->value) {
                $requireCreator();
                $requireManage();
                $this->sop->delete($workspace, $kid);

                return new JsonResponse(['data' => ['deleted' => true]]);
            }

            if ($method === RequestMethod::PATCH->value) {
                $requireEdit();
                if (!$isCreator) {
                    unset($body['learner_visible'], $body['folder_id'], $body['pinned']);
                }
                // The editor keeps the history and the thread it has: a save each second does not carry them.
                $light = !empty($body['light']);
                $saved = $this->sop->saveDraft($workspace, $user, $kid, $body, $light);
                if (!empty($saved['conflict'])) {
                    if (isset($saved['sop']) && is_array($saved['sop'])) {
                        $saved['sop']['my_access'] = $access;
                    }

                    return new JsonResponse(['data' => $saved], StatusCode::CONFLICT);
                }
                if (!$isCreator) {
                    $saved = $this->sop->get($workspace, $kid, false, $access, $user, $light);
                }
                $saved['my_access'] = $access;

                return new JsonResponse(['data' => $saved]);
            }

            $state = $this->sop->get($workspace, $kid, $isCreator, $access, $user);
            $state['my_access'] = $access;

            return new JsonResponse(['data' => $state]);
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }

    private function streamInterview(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $kid,
        string $message,
        string $access,
    ): string {
        ignore_user_abort(false);
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $send = static function (string $event, array $data) use ($access): void {
            if (isset($data['sop']) && is_array($data['sop'])) {
                $data['sop']['my_access'] = $access;
            }
            echo "event: {$event}\ndata: " . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
            flush();
        };

        try {
            $this->sop->streamInterviewTurn(
                $workspace,
                $user,
                $kid,
                $message,
                $send,
                static fn(): bool => connection_aborted() !== 0,
            );
        } catch (RuntimeException $e) {
            $send('error', ['message' => ProviderNames::hide($e->getMessage())]);
        } catch (Throwable) {
            $send('error', ['message' => "La réponse de l'IA s'est arrêtée avant la fin."]);
        }

        return '';
    }

    private function serveCapture(WorkspaceEntity $workspace, UserEntity $user, string $capture, bool $isCreator): ResponseInterface
    {
        $safe = strtolower(trim($capture));
        if (preg_match('/\A[a-f0-9]{12}_cap_[a-z0-9_-]{1,64}\.(png|mp4)\z/', $safe) !== 1) {
            throw new NotFoundException(param: 'capture');
        }
        if (!$isCreator && !$this->sop->canLearnerReadCapture($workspace, $user, $safe)) {
            throw new NotFoundException(param: 'capture');
        }
        $key = sprintf('workspaces/%s/captures/%s', $workspace->getId(), $safe);
        $bytes = $this->store->read($key);
        if ($bytes === '') {
            throw new NotFoundException(param: 'capture');
        }
        $ext = pathinfo($safe, PATHINFO_EXTENSION);
        $mime = $ext === 'mp4' ? 'video/mp4' : 'image/png';
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($bytes);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => $mime,
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => sprintf('inline; filename="%s"', $safe),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
