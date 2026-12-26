<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Tenancy;

use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The current workspace of this request, and the only door to
 * {@see WorkspaceFilter}. The filter is on from the start of the process
 * (DoctrineBootstrapper) and stays on unless disable() or global() says
 * otherwise. Their callers are the whole list of global accesses:
 *
 * - disable(): cron.php, bin/console, /admin (AuthorizationMiddleware);
 * - global(): payment webhooks and callbacks, reading an invitation by its
 *   token, deleting one's own account, reading a workstation by its token and
 *   a pairing code by its hash, a page of a guide by its signed link (render).
 *
 * within() is the way back in, for a task of the cron that works company by company, and for a work of the agent.
 */
class WorkspaceScope
{
    private ?Id $workspace = null;
    private ?Id $user = null;
    private bool $isGlobal = false;
    private bool $learnerView = false;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** Who is asking: their own memberships read, nothing else yet. */
    public function identify(UserEntity $user): void
    {
        $this->user = $user->getId();
        $this->apply();
    }

    /** The caller has checked that the user belongs to the workspace. */
    public function enter(WorkspaceEntity $workspace, UserEntity $user): void
    {
        $this->workspace = $workspace->getId();
        $this->identify($user);
    }

    /** The caller has authenticated a workstation of this workspace. Nobody's memberships read. */
    public function enterAsWorkstation(WorkspaceEntity $workspace): void
    {
        $this->workspace = $workspace->getId();
        $this->apply();
    }

    /** Who pays an action of this request: its workspace; null outside one or while global (the platform's own work). */
    public function workspaceId(): ?Id
    {
        return $this->isGlobal ? null : $this->workspace;
    }

    public function userId(): ?Id
    {
        return $this->user;
    }

    /**
     * Whether the current HTTP request explicitly selected the Learner / member space
     * (`X-DemoBox-View: learner` or `demobox_view=learner` cookie). When true, owners/admins/creators
     * are evaluated by the server as regular `learner` members of the company.
     */
    public function setLearnerView(bool $active): void
    {
        $this->learnerView = $active;
    }

    public function isLearnerView(): bool
    {
        return $this->learnerView;
    }

    public function isCurrent(WorkspaceEntity $workspace): bool
    {
        return $this->isGlobal || $this->workspace?->equals($workspace->getId()) === true;
    }

    /** For the rest of the process. */
    public function disable(): void
    {
        $this->isGlobal = true;
        $this->apply();
    }

    /**
     * @template T
     * @param callable():T $access
     * @return T
     */
    public function global(callable $access): mixed
    {
        $wasGlobal = $this->isGlobal;
        $this->isGlobal = true;
        $this->apply();

        try {
            return $access();
        } finally {
            $this->isGlobal = $wasGlobal;
            $this->apply();
        }
    }

    /**
     * As if inside this workspace, then back to how it was: the cron, company by company, nobody's memberships read;
     * and a work of the agent, in the name of the person who asked for it.
     *
     * @template T
     * @param callable():T $access
     * @return T
     */
    public function within(WorkspaceEntity|Id $workspace, callable $access, ?UserEntity $as = null): mixed
    {
        [$was, $wasUser, $wasGlobal] = [$this->workspace, $this->user, $this->isGlobal];
        $this->workspace = $workspace instanceof Id ? $workspace : $workspace->getId();
        $this->user = $as?->getId() ?? $this->user;
        $this->isGlobal = false;
        $this->apply();

        try {
            return $access();
        } finally {
            [$this->workspace, $this->user, $this->isGlobal] = [$was, $wasUser, $wasGlobal];
            $this->apply();
        }
    }

    /** Back to the state of a new process; a test plays several requests in one. */
    public function reset(): void
    {
        $this->workspace = null;
        $this->user = null;
        $this->isGlobal = false;
        $this->learnerView = false;
        $this->apply();
    }

    /** A filter keeps its parameters until it is replaced. */
    private function apply(): void
    {
        $filters = $this->em->getFilters();
        if ($filters->isEnabled(WorkspaceFilter::NAME)) {
            $filters->disable(WorkspaceFilter::NAME);
        }

        if ($this->isGlobal) {
            return;
        }

        $filter = $filters->enable(WorkspaceFilter::NAME);
        if ($this->workspace !== null) {
            $filter->setParameter('workspace', $this->workspace->getValue()->getHex()->toString());
        }
        if ($this->user !== null) {
            $filter->setParameter('user', $this->user->getValue()->getHex()->toString());
        }
    }
}
