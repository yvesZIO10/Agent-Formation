<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use Access\Application\Services\AdminAccessLog;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Laminas\Diactoros\Stream;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** What platform administrators opened in this workspace, for its owner only (trou n°6). */
#[Route('/missions/admin-access', RequestMethod::GET)]
final class AdminAccessRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private AdminAccessLog $log)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $user = $request->getAttribute(UserEntity::class);
        if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) {
            return new JsonResponse(['code' => 'authentication_required'], StatusCode::UNAUTHORIZED);
        }
        if (!$workspace->getOwner()->getId()->equals($user->getId())) {
            return new JsonResponse(['code' => 'workspace_owner_required'], StatusCode::FORBIDDEN);
        }
        $query = $request->getQueryParams();
        $folder = is_string($query['folder'] ?? null) && $query['folder'] !== '' ? $query['folder'] : null;
        if (($query['format'] ?? '') === 'csv') {
            return self::csv($this->log->entries($workspace, $folder, 5000));
        }

        return new JsonResponse(
            ['data' => $this->log->entries($workspace, $folder)],
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    /** @param list<array<string,string>> $entries */
    private static function csv(array $entries): ResponseInterface
    {
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, [__('Date'), __('Administrator'), __('Kind'), __('Item'), __('Folder'), __('Action')], ';');
        foreach ($entries as $entry) {
            fputcsv(
                $out,
                [$entry['at'], $entry['admin'], $entry['kind'], $entry['item'], $entry['folder'], $entry['action']],
                ';',
            );
        }
        rewind($out);

        return new Response(new Stream($out), StatusCode::OK, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="admin-access-' . date('Y-m-d') . '.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
