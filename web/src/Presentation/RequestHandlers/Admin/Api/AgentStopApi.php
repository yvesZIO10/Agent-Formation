<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Ai\Application\AgentLimits;
use Conversation\Application\ConversationWorks;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Application\Commands\SaveOptionCommand;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/** The emergency stop of the agents, for every company, and whether their workers keep up (« Statut »). */
#[Route(path: '/agents', method: RequestMethod::GET)]
#[Route(path: '/agents/[stop|start:action]', method: RequestMethod::POST)]
class AgentStopApi extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private AgentLimits $limits,
        private ConversationWorks $works,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $action = $request->getAttribute('action');
        if (is_string($action)) {
            $this->dispatcher->dispatch(new SaveOptionCommand('ai', json_encode(['stopped_at' => $action === 'stop' ? date(DATE_ATOM) : null], JSON_THROW_ON_ERROR)));
            // The answer says what is in the database, as the agents read it.
            $this->em->flush();
            /** @var UserEntity */
            $admin = $request->getAttribute(UserEntity::class);
            $this->audit->recordBestEffort('platform.agent.' . ($action === 'stop' ? 'stopped' : 'started'), 'success', 'admin', (string) $admin->getId(), 'platform', null, null, []);
        }

        return new JsonResponse(['data' => $this->limits->stopped() + ['late' => $this->works->late()]], headers: ['Cache-Control' => 'no-store']);
    }
}
