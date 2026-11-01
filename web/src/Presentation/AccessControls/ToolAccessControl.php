<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Whether a workspace may use a tool at all.
 *
 * Two gates stack: the operator switches a tool on for the whole installation,
 * and a plan includes it for the workspace. Both have to say yes.
 *
 * The Writer adds a third condition of its own — it needs Chat. A preset is
 * answered in a wizard that starts a chat, so a plan granting the Writer
 * without Chat buys a wizard whose output lands in a tool the user cannot open.
 * The two are one entitlement in practice, and this is where that is written
 * down.
 *
 * A workspace with no subscription has no plan to read, and is left alone —
 * the same way the rest of the codebase treats it.
 */
class ToolAccessControl
{
    public function __construct(
        #[Inject('option.features.chat.is_enabled')]
        private bool $chatEnabled = false,

        #[Inject('option.features.writer.is_enabled')]
        private bool $writerEnabled = false,
    ) {}

    public function isChatGranted(WorkspaceEntity $workspace): bool
    {
        if (!$this->chatEnabled) {
            return false;
        }

        $config = $workspace->getSubscription()?->getPlan()->getConfig();

        return !$config || $config->chat->isEnabled;
    }

    public function isWriterGranted(WorkspaceEntity $workspace): bool
    {
        if (!$this->writerEnabled || !$this->isChatGranted($workspace)) {
            return false;
        }

        $config = $workspace->getSubscription()?->getPlan()->getConfig();

        return !$config || $config->writer->isEnabled;
    }

    /**
     * 404 rather than 403 when the operator has switched the tool off: to this
     * installation the endpoint does not exist, and saying "forbidden" would
     * imply a plan could unlock it.
     */
    public function denyUnlessChatGranted(WorkspaceEntity $workspace): void
    {
        if (!$this->chatEnabled) {
            throw new HttpException(statusCode: StatusCode::NOT_FOUND);
        }

        if (!$this->isChatGranted($workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    public function denyUnlessWriterGranted(WorkspaceEntity $workspace): void
    {
        if (!$this->writerEnabled) {
            throw new HttpException(statusCode: StatusCode::NOT_FOUND);
        }

        $this->denyUnlessChatGranted($workspace);

        if (!$this->isWriterGranted($workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }
}
