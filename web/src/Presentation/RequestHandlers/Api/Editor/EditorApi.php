<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\Api;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Path('/editor/documents')]
abstract class EditorApi extends Api
{
    protected function document(
        ServerRequestInterface $request,
        Dispatcher $dispatcher,
        LibraryItemAccessControl $accessControl,
        Permission $permission = Permission::LIBRARY_ITEM_READ
    ): DocumentEntity {
        try {
            $item = $dispatcher->dispatch(
                new ReadLibraryItemCommand($request->getAttribute('id'))
            );
        } catch (LibraryItemNotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        if (!$item instanceof DocumentEntity) {
            throw new NotFoundException(param: 'id');
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        if (
            $user->getRole() !== Role::ADMIN
            && !$item->getWorkspace()->getId()->equals($workspace->getId())
        ) {
            throw new NotFoundException(param: 'id');
        }

        try {
            $accessControl->denyUnlessGranted($permission, $user, $item);
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        return $item;
    }

    protected function assertSameWorkspace(
        ServerRequestInterface $request,
        WorkspaceEntity $workspace
    ): void {
        /** @var WorkspaceEntity $current */
        $current = $request->getAttribute(WorkspaceEntity::class);
        if (!$workspace->getId()->equals($current->getId())) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    /**
     * Browsers submit JSON payloads as nested objects in this stack. Normalize
     * them before passing data to review services that expect arrays.
     */
    protected function payloadArray(mixed $value): array
    {
        $payload = $this->normalizePayloadValue($value);

        return is_array($payload) ? $payload : [];
    }

    private function normalizePayloadValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(
                fn(mixed $item): mixed => $this->normalizePayloadValue($item),
                $value
            );
        }

        if (is_object($value)) {
            return $this->normalizePayloadValue(get_object_vars($value));
        }

        return $value;
    }
}
