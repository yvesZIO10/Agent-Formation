<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebImport;

use Easy\Router\Attributes\Path;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Ramsey\Uuid\UuidFactory;
use Throwable;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\RequestHandlers\Api\WorkFolders\WorkFoldersApi;

// Relatif au prefixe du parent (`/work-folders`), comme WorkFolderWatchesApi.
// Le repeter ici produisait /api/work-folders/work-folders/... : les routes
// existaient, aucune n'etait joignable.
#[Path('/[uuid:folder_id]/web-import')]
abstract class WorkFolderWebImportApi extends WorkFoldersApi
{
    use AuthorizesWorkFolderAccess;
    use FindsWorkFolder;

    private ?UuidFactory $uuidFactory = null;

    protected function idempotencyKey(
        ServerRequestInterface $request,
    ): string {
        $key = trim($request->getHeaderLine('Idempotency-Key'));
        if ($key === '') {
            return $this->uuids()->uuid7()->toString();
        }
        try {
            return $this->uuids()->fromString($key)->toString();
        } catch (Throwable) {
            throw new ValidationException(
                'The Idempotency-Key header must contain a valid UUID.',
                'Idempotency-Key',
            );
        }
    }

    private function uuids(): UuidFactory
    {
        return $this->uuidFactory ??= new UuidFactory();
    }
}
