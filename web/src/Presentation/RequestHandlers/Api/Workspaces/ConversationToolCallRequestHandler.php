<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\InsufficientCreditsException;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * The click on a confirmation card: the only way a call that waits runs
 * (criterion 14). Only the creator of the thread can click, and only once.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/tool-calls/[uuid:call]', method: RequestMethod::POST)]
class ConversationToolCallRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationEvents $events,
        private AfterResponse $after,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->validator->validateRequest($request, ['decision' => 'required|string|in:confirm,cancel']);
        $body = $request->getParsedBody();
        $confirmed = $body->decision === 'confirm';
        $payload = [];
        if (isset($body->answers)) {
            $decodedAnswers = json_decode(json_encode($body->answers, JSON_THROW_ON_ERROR), true);
            if (is_array($decodedAnswers)) {
                $payload['answers'] = $decodedAnswers;
            }
        }
        if (isset($body->skipped)) {
            $payload['skipped'] = (bool) $body->skipped;
        }
        if ($confirmed) {
            $this->ensureSubscribed($workspace);
        }

        $call = $this->em->find(ConversationToolCallEntity::class, new Id($request->getAttribute('call')));
        if (!$call instanceof ConversationToolCallEntity || $call->getConversation() !== $conversation) {
            throw new NotFoundException(param: 'call');
        }

        $since = $this->events->last($conversation);
        if (!$this->turns->claim($conversation)) {
            throw $this->busy();
        }
        $user = $this->user($request);
        try {
            if (!$call->isPending()) {
                throw new HttpException(
                    message: 'This action was already decided.',
                    statusCode: StatusCode::CONFLICT,
                    errorCode: 'tool_call_decided',
                );
            }
            $answer = $this->turns->decide($call, $user, $confirmed, $payload);
        } catch (InsufficientCreditsException $e) {
            $this->turns->release($conversation);
            throw new HttpException(
                message: $e->member ? 'Your credit cap for these 30 days is reached.' : 'The credit of the company is used up.',
                statusCode: StatusCode::PAYMENT_REQUIRED,
                errorCode: $e->member ? 'member_credits_exhausted' : 'credits_exhausted',
                previous: $e,
            );
        } catch (HttpException $e) {
            $this->turns->release($conversation);
            throw $e;
        } catch (\Throwable $e) {
            $this->turns->release($conversation);
            throw $e;
        }

        if ($answer) {
            $this->after->later($this->turns->later($conversation, $user));
        } else {
            $this->turns->release($conversation);
        }

        return new JsonResponse([
            'status' => $call->getStatus()->value,
            'after' => $since,
            // False for a call made at the voice: no turn of Claude, the browser tells GPT.
            'answering' => $answer,
            'tool_call' => $this->turns->callView($call),
        ], StatusCode::ACCEPTED);
    }
}
