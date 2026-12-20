<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Ai\Application\AiModels;
use Billing\Application\Services\Credits;
use Conversation\Application\ConversationEvents;
use Conversation\Application\ConversationTurns;
use Conversation\Infrastructure\AfterResponse;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Regenerate: drops the last answer and lets Claude (or another chosen model) answer again. */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/regenerate', method: RequestMethod::POST)]
class ConversationRegenerateRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private ConversationTurns $turns,
        private ConversationEvents $events,
        private AfterResponse $after,
        private Validator $validator,
        private AiModels $models,
        private Credits $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $conversation = $this->conversation($this->em, $request, $workspace);
        $this->ensureSubscribed($workspace);
        $user = $this->user($request);
        $this->credits->assertCanConsume($workspace, null, $user->getId());

        $body = $request->getParsedBody();
        $model = is_object($body) && isset($body->model) && is_string($body->model) && trim($body->model) !== ''
            ? trim($body->model)
            : null;
        $effort = is_object($body) && isset($body->effort) && is_string($body->effort) && trim($body->effort) !== ''
            ? trim($body->effort)
            : null;
        if ($model !== null) {
            $offered = $this->models->forConversation($workspace, $model);
            if ($offered === null) {
                throw new ValidationException("Ce modèle n'est pas proposé à votre forfait.", 'model');
            }
            if ($effort !== null && !in_array($effort, $offered->getEfforts(), true)) {
                throw new ValidationException("Ce modèle ne propose pas cet effort.", 'effort');
            }
        }

        $since = $this->events->last($conversation);
        if (!$this->turns->claim($conversation)) {
            throw $this->busy();
        }
        try {
            if ($model !== null) {
                $conversation->useModel($model);
                $conversation->useEffort($effort);
            }
            if (!$this->turns->forgetLastAnswer($conversation)) {
                $this->turns->release($conversation);
                throw new HttpException(
                    message: 'There is nothing to answer again.',
                    statusCode: StatusCode::CONFLICT,
                    errorCode: 'nothing_to_regenerate',
                );
            }
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->turns->release($conversation);
            throw $e;
        }
        $this->after->later($this->turns->later($conversation, $user));

        return new JsonResponse(['after' => $since, 'model' => $conversation->getModel()], StatusCode::ACCEPTED);
    }
}
