<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\TrainingRequestConflict;
use Agent\Application\TutorialReplays;
use Agent\Domain\Entities\TrainingRequestEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Library;
use Learning\Domain\Entities\SoftwareEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/**
 * Chapter-level maintenance & update cycles for filmed tutorials (Lot 8):
 * list replays, trigger software check or selective chapter replay, confirm
 * which chapters to re-record after a diff, or cancel an active cycle.
 */
#[Route(path: '/[uuid:id]/replays', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/replays', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/replays/[uuid:rid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/replays/[uuid:rid]/compare', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/replays/[uuid:rid]/record', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/replays/[uuid:rid]/validate', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/replays/[uuid:rid]/reject', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/replays/[uuid:rid]/rollback', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/replays/[uuid:rid]/cancel', method: RequestMethod::POST)]
class TutorialReplaysRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private TutorialReplays $replays,
        private Library $library,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        $method = $request->getMethod();
        $rid = $request->getAttribute('rid');
        $path = $request->getUri()->getPath();

        if ($method === RequestMethod::GET->value && $rid === null) {
            $query = $request->getQueryParams();
            $items = $this->replays->list(
                is_string($query['request_id'] ?? null) ? $query['request_id'] : null,
                is_string($query['software_id'] ?? null) ? $query['software_id'] : null,
                is_string($query['status'] ?? null) ? $query['status'] : null,
            );

            return new JsonResponse(['object' => 'list', 'data' => $items]);
        }

        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            if ($method === RequestMethod::POST->value && $rid === null) {
                $targetVersion = is_string($body['target_version'] ?? null) ? $body['target_version'] : null;

                // Bulk check for all outdated tutorials of a software.
                if (is_string($body['software_id'] ?? null) && trim($body['software_id']) !== '') {
                    $software = $this->library->filed(SoftwareEntity::class, $body['software_id'], $workspace);
                    if (!$software instanceof SoftwareEntity) {
                        throw new NotFoundException(param: 'software_id');
                    }
                    $started = $this->replays->startForSoftware($software, $user, $targetVersion);

                    return new JsonResponse(
                        ['object' => 'list', 'data' => array_map($this->replays->view(...), $started)],
                        StatusCode::CREATED,
                    );
                }

                $requestId = is_string($body['request_id'] ?? null) ? $body['request_id'] : '';
                if (preg_match('/\A[0-9a-f-]{36}\z/i', $requestId) !== 1) {
                    throw new InvalidArgumentException('Indiquez request_id ou software_id.');
                }
                $training = $this->em->find(TrainingRequestEntity::class, new Id($requestId));
                if (!$training instanceof TrainingRequestEntity || !$training->getWorkspace()->getId()->equals($workspace->getId())) {
                    throw new NotFoundException(param: 'request_id');
                }

                $mode = is_string($body['mode'] ?? null) ? $body['mode'] : 'check';
                if ($mode === 'chapters') {
                    $steps = is_array($body['steps'] ?? null) ? $body['steps'] : [];
                    $replay = $this->replays->startChapters($training, $user, $steps, $targetVersion);
                } elseif ($mode === 'check') {
                    $replay = $this->replays->startCheck($training, $user, $targetVersion);
                } else {
                    throw new InvalidArgumentException('Le mode de rejeu attendu est check ou chapters.');
                }

                return new JsonResponse(['data' => $this->replays->view($replay)], StatusCode::CREATED);
            }

            $replay = $this->replays->find((string) $rid, $workspace);
            if ($replay === null) {
                throw new NotFoundException(param: 'rid');
            }

            if ($method === RequestMethod::GET->value) {
                if (str_ends_with($path, '/compare')) {
                    return new JsonResponse(['data' => $this->replays->compare($replay)]);
                }

                return new JsonResponse(['data' => $this->replays->view($replay)]);
            }

            if (str_ends_with($path, '/record')) {
                $steps = array_key_exists('steps', $body)
                    ? (is_array($body['steps']) ? $body['steps'] : throw new InvalidArgumentException('steps doit être une liste de numéros de chapitre.'))
                    : null;

                return new JsonResponse(['data' => $this->replays->view($this->replays->queueChapterRecording($replay, $user, $steps))]);
            }

            if (str_ends_with($path, '/validate')) {
                $notify = ($body['notify_learners'] ?? false) === true;

                return new JsonResponse(['data' => $this->replays->validate($replay, $user, $notify)]);
            }

            if (str_ends_with($path, '/reject')) {
                $reason = is_string($body['reason'] ?? null) ? $body['reason'] : null;

                return new JsonResponse(['data' => $this->replays->view($this->replays->reject($replay, $user, $reason))]);
            }

            if (str_ends_with($path, '/rollback')) {
                return new JsonResponse(['data' => $this->replays->rollback($replay, $user)]);
            }

            if (str_ends_with($path, '/cancel')) {
                return new JsonResponse(['data' => $this->replays->view($this->replays->cancel($replay, $user))]);
            }

            throw new NotFoundException(param: 'rid');
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_replay',
            );
        } catch (TrainingRequestConflict $conflict) {
            throw new HttpException(
                message: $conflict->getMessage(),
                statusCode: StatusCode::CONFLICT,
                errorCode: $conflict->reason,
            );
        }
    }
}
