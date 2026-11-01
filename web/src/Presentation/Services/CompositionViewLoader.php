<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\CompositionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

final readonly class CompositionViewLoader
{
    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $access,
    ) {
    }

    public function findReadable(
        string $resourceId,
        UserEntity $user,
    ): ?CompositionEntity {
        try {
            $composition = $this->dispatcher->dispatch(
                new ReadLibraryItemCommand($resourceId)
            );
        } catch (LibraryItemNotFoundException) {
            return null;
        }

        if (
            !$composition instanceof CompositionEntity
            || !$this->access->isGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $composition
            )
        ) {
            return null;
        }

        return $composition;
    }
}
