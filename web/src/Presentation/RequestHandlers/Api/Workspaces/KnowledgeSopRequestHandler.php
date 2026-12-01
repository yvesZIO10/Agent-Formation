<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Assistant\Application\SopStudio;
use Conversation\Infrastructure\LiveSessions;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Complete API surface for the SOP Process Studio inside the Enterprise Knowledge Base:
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
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/interview
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/voice/session
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/voice/tools
 * - POST /[uuid:id]/knowledge/sop/[uuid:kid]/voice/items
 */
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
#[Route(path: '/[uuid:id]/knowledge/sop/[uuid:kid]/interview', method: RequestMethod::POST)]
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
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $this->user($request);
        $wsId = (string) $request->getAttribute('id');
        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $wsId);
        $wsRole = $this->ac->roleOf($user, $workspace)?->value ?? 'learner';

        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $kid = (string) ($request->getAttribute('kid') ?? '');
        $body = json_decode(json_encode($request->getParsedBody() ?? []), true);
        if (!is_array($body)) {
            $body = [];
        }

        try {
            if ($method === RequestMethod::GET->value && str_ends_with($path, '/knowledge/sop/templates')) {
                return new JsonResponse(['data' => $this->sop->listWorkspaceTemplates($workspace)]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/knowledge/sop/templates')) {
                $created = $this->sop->createCustomTemplate($workspace, $user, $body);

                return new JsonResponse(['data' => $created], StatusCode::CREATED);
            }

            $tid = (string) ($request->getAttribute('tid') ?? '');
            if ($method === RequestMethod::DELETE->value && $tid !== '' && str_contains($path, '/knowledge/sop/templates/')) {
                $this->sop->deleteCustomTemplate($workspace, $user, $tid, $wsRole);

                return new JsonResponse(['data' => ['deleted' => true]]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/knowledge/sop')) {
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
                $synced = $this->sop->sync($workspace, $user, $kid, $sinceRev, $mode);
                $synced['my_access'] = $access;
                if (isset($synced['sop']) && is_array($synced['sop'])) {
                    $synced['sop']['my_access'] = $access;
                }

                return new JsonResponse(['data' => $synced]);
            }

            if ($method === RequestMethod::PUT->value && str_ends_with($path, '/access')) {
                $requireManage();
                $rules = is_array($body['rules'] ?? null) ? $body['rules'] : [];

                return new JsonResponse(['data' => $this->sop->updateAccess($workspace, $kid, $rules)]);
            }

            if ($method === RequestMethod::GET->value && str_ends_with($path, '/pdf')) {
                $q = $request->getQueryParams();
                $ver = isset($q['version']) && is_numeric($q['version']) ? (int) $q['version'] : null;
                $pdf = $this->sop->exportPdf($workspace, $kid, $ver);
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

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/publish')) {
                $requireManage();
                $changelog = is_string($body['changelog'] ?? null) ? $body['changelog'] : null;
                $source = is_string($body['source'] ?? null) ? $body['source'] : 'manual';
                $res = $this->sop->publish($workspace, $user, $kid, $changelog, $source);
                $res['my_access'] = $access;

                return new JsonResponse(['data' => $res]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/restore')) {
                $requireManage();
                $ver = (int) ($request->getAttribute('ver') ?? 0);
                $publish = (bool) ($body['publish'] ?? false);
                $res = $this->sop->restoreVersion($workspace, $user, $kid, $ver, $publish);
                $res['my_access'] = $access;

                return new JsonResponse(['data' => $res]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/interview')) {
                $requireEdit();
                $message = (string) ($body['message'] ?? '');
                $res = $this->sop->interviewTurn($workspace, $user, $kid, $message);
                if (isset($res['sop']) && is_array($res['sop'])) {
                    $res['sop']['my_access'] = $access;
                }

                return new JsonResponse(['data' => $res]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/assist')) {
                $requireEdit();
                $text = $this->sop->assistSelection($workspace, $kid, $body);

                return new JsonResponse(['data' => ['text' => $text]]);
            }

            if ($method === RequestMethod::GET->value && str_ends_with($path, '/comments')) {
                return new JsonResponse(['data' => $this->sop->listComments($workspace, $kid)]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/comments')) {
                $res = $this->sop->createComment($workspace, $user, $kid, $body);

                return new JsonResponse(['data' => $res], StatusCode::CREATED);
            }

            $cid = (string) ($request->getAttribute('cid') ?? '');
            if ($cid !== '' && str_contains($path, '/comments/')) {
                if ($method === RequestMethod::PATCH->value) {
                    $res = $this->sop->updateComment($workspace, $user, $kid, $cid, $body, $access);

                    return new JsonResponse(['data' => $res]);
                }
                if ($method === RequestMethod::DELETE->value) {
                    $res = $this->sop->deleteComment($workspace, $user, $kid, $cid, $access);

                    return new JsonResponse(['data' => $res]);
                }
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/voice/session')) {
                $requireEdit();
                $sdp = trim((string) ($body['sdp'] ?? ''));
                if ($sdp === '') {
                    throw new RuntimeException('Offre SDP WebRTC manquante.');
                }
                $state = $this->sop->get($workspace, $kid);

                return new JsonResponse($this->live->openSopInterview($state, $sdp));
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/voice/tools')) {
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
                            'sop' => $exec['sop'],
                        ],
                    ],
                    'output' => json_encode($exec['result'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                ]);
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/voice/items')) {
                $requireEdit();
                $role = ($body['role'] ?? '') === 'user' ? 'user' : 'assistant';
                $text = trim((string) ($body['text'] ?? ''));
                if ($text !== '') {
                    $this->sop->appendMessage($workspace, $kid, $role, $text, null, $role === 'user' ? $user : null);
                }

                return new JsonResponse(['message_id' => Uuid::uuid7()->toString()]);
            }

            if ($method === RequestMethod::DELETE->value) {
                $requireManage();
                $this->sop->delete($workspace, $kid);

                return new JsonResponse(['data' => ['deleted' => true]]);
            }

            if ($method === RequestMethod::PATCH->value) {
                $requireEdit();
                $saved = $this->sop->saveDraft($workspace, $user, $kid, $body);
                if (!empty($saved['conflict'])) {
                    if (isset($saved['sop']) && is_array($saved['sop'])) {
                        $saved['sop']['my_access'] = $access;
                    }

                    return new JsonResponse(['data' => $saved], StatusCode::CONFLICT);
                }
                $saved['my_access'] = $access;

                return new JsonResponse(['data' => $saved]);
            }

            $state = $this->sop->get($workspace, $kid);
            $state['my_access'] = $access;

            return new JsonResponse(['data' => $state]);
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY);
        }
    }
}
