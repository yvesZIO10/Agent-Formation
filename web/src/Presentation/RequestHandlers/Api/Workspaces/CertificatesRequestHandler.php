<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Learning\Application\Certificates;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\RenderRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The certificates (lot 6, palier 4, PR 5). Each member: theirs, and the PDF of theirs. Who manages the company:
 * the template and its preview, every certificate, revoke and restore.
 */
#[Route(path: '/[uuid:id]/certificates/mine', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/certificates', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/certificates/template', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/certificates/preview', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/certificates/[uuid:cid]/[revoke|restore:action]', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/certificates/[uuid:cid]/pdf', method: RequestMethod::GET)]
class CertificatesRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Certificates $certificates,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();
        $cid = $request->getAttribute('cid');

        if (str_ends_with($path, '/mine') || str_ends_with($path, '/pdf')) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));
            if (str_ends_with($path, '/mine')) {
                // What was finished and has no certificate yet is delivered now, without waiting for the cron.
                $this->certificates->deliver($user->getId());

                return new JsonResponse(['data' => array_map(self::view(...), $this->certificates->mine($workspace, $user->getId()))], headers: ['Cache-Control' => 'no-store']);
            }

            return $this->pdf($workspace, $user, (string) $cid);
        }

        $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_MANAGE, $user, $request->getAttribute('id'));
        if (str_ends_with($path, '/preview')) {
            return $this->preview($workspace, $request->getQueryParams());
        }
        try {
            if ($request->getMethod() === RequestMethod::PUT->value) {
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $this->certificates->saveTemplate($workspace, is_array($body) ? $body : []);
            }
            if ($cid !== null) {
                if ($this->certificates->find($workspace, (string) $cid) === null) {
                    throw new NotFoundException(param: 'cid');
                }
                if ($request->getAttribute('action') === 'revoke') {
                    $body = (array) $request->getParsedBody();
                    $this->certificates->revoke($workspace, (string) $cid, trim($user->getFirstName()->value . ' ' . $user->getLastName()->value), $body['reason'] ?? null);
                } else {
                    $this->certificates->restore($workspace, (string) $cid);
                }
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_certificate');
        }

        return new JsonResponse(['data' => [
            'template' => $this->certificates->template($workspace),
            'defaults' => Certificates::defaults(),
            'certificates' => array_map(self::view(...), $this->certificates->all($workspace)),
        ]], headers: ['Cache-Control' => 'no-store']);
    }

    /** The PDF, for whom it was delivered to or who manages the company; a 404 for anyone else. */
    private function pdf(WorkspaceEntity $workspace, UserEntity $user, string $id): ResponseInterface
    {
        $certificate = $this->certificates->find($workspace, $id);
        // A revoked one is no longer handed to whom it was delivered: the public page says it is revoked.
        $manager = $this->ac->canManageWorkspace($user, $workspace);
        $allowed = $certificate !== null && ($manager || ($certificate['user_id'] === (string) $user->getId() && !$certificate['revoked']));
        $bytes = $allowed ? $this->certificates->pdf($certificate) : null;
        if ($bytes === null) {
            throw new NotFoundException(param: 'cid');
        }
        $stream = new Stream('php://temp', 'wb+');
        $stream->write($bytes);
        $stream->rewind();
        $name = 'attestation-' . strtolower(str_replace('-', '', $certificate['code'])) . '.pdf';

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$name}\"",
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The certificate as the template being written prints it, filled with an example.
     *
     * @param array<string,mixed> $query
     */
    private function preview(WorkspaceEntity $workspace, array $query): ResponseInterface
    {
        try {
            $template = Certificates::checked($query + $this->certificates->template($workspace));
        } catch (InvalidArgumentException) {
            $template = $this->certificates->template($workspace);
        }
        $html = $this->certificates->html($workspace, [
            'template' => $template + ['company' => $workspace->getName()->value],
            'kind' => ($query['kind'] ?? '') === 'path' ? 'path' : 'course',
            'name' => 'Awa Diallo',
            'title' => 'Prise en main de Word',
            'completed_on' => date('Y-m-d'),
            'code' => 'K7Q2-9XMB-4TRA',
        ]);

        return RenderRequestHandler::html($html, 'https://none.invalid', "'self'");
    }

    /**
     * @param array<string,mixed> $c
     * @return array<string,mixed>
     */
    private static function view(array $c): array
    {
        return array_intersect_key($c, array_flip([
            'id', 'kind', 'item_id', 'code', 'name', 'title', 'completed_on', 'issued_at', 'pdf', 'revoked', 'revoked_at', 'revoked_by', 'revoked_reason', 'verify_url',
        ]));
    }
}
