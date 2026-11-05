<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Router\Attributes\Middleware;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\WorkstationMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;

/** The routes behind a workstation token. */
#[Middleware(WorkstationMiddleware::class)]
abstract class WorkstationApi extends AgentApi
{
    protected function workstation(ServerRequestInterface $request): WorkstationEntity
    {
        return $request->getAttribute(WorkstationEntity::class);
    }

    /** A run of this workstation. The filter hides the other companies, this hides the other machines. */
    protected function ownRun(EntityManagerInterface $em, ServerRequestInterface $request): AgentRunEntity
    {
        $run = $em->find(AgentRunEntity::class, new Id($request->getAttribute('id')));

        if (!$run instanceof AgentRunEntity || !$run->getWorkstation()->getId()->equals($this->workstation($request)->getId())) {
            throw new NotFoundException(param: 'id');
        }

        return $run;
    }
}
