<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\TrainingRequestConflict;
use Agent\Application\TrainingRequests;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The canvas saves the document of the version it shows. Words only: the
 * version is rewritten. A gesture: a new version, rehearsed at once. Never a
 * validation nor a recording: those wait for their cards.
 */
#[Route(path: '/[uuid:id]/conversations/[uuid:cid]/request/scenario', method: RequestMethod::PUT)]
class ConversationScenarioRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private TrainingRequests $requests,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $training = $this->conversation($this->em, $request, $this->workspace($this->ac, $request))->getTrainingRequest();
        if ($training === null) {
            throw new NotFoundException(param: 'cid');
        }

        $document = json_decode((string) json_encode($request->getParsedBody()), true);
        $document = is_array($document) ? $document : [];

        try {
            $rehearsed = $this->requests->save($training, $this->user($request), $document, (int) ($document['base'] ?? 0));
        } catch (TrainingRequestConflict $conflict) {
            throw new HttpException(message: $conflict->getMessage(), statusCode: StatusCode::CONFLICT, errorCode: $conflict->reason);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_scenario');
        }

        return new JsonResponse(['data' => ['rehearsed' => $rehearsed, 'request' => $this->requests->progress($training)]]);
    }
}
