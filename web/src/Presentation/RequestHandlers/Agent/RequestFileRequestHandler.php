<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Domain\Entities\TrainingRequestEntity;
use Conversation\Application\ConversationAttachments;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\PrivateFileResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * The sample file of a request (décision du 11/11), for the PC of its author only: the one that plays it. Another
 * PC, of the company or not, is told nothing exists.
 */
#[Route(path: '/requests/[uuid:id]/file', method: RequestMethod::GET)]
class RequestFileRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private ConversationAttachments $attachments,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $training = $this->em->find(TrainingRequestEntity::class, new Id($request->getAttribute('id')));
        $owner = $this->workstation($request)->getUser();
        $sample = $training?->getSample();
        if ($sample === null || $owner === null || $training->getRequestedBy()?->getId()->equals($owner->getId()) !== true) {
            throw new NotFoundException(param: 'id');
        }

        return new PrivateFileResponse($this->attachments->contents($sample), $sample->getName(), allowInline: false);
    }
}
