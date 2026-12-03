<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\MediaPlayback;
use Agent\Application\TrainingRequests;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\TrainingRequestResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** Lists and creates training requests. The simple page of lot 2, until the conversation of lot 3. */
#[Route(path: '/[uuid:id]/training-requests', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/training-requests', method: RequestMethod::POST)]
class TrainingRequestsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private TrainingRequests $requests,
        private MediaPlayback $playback,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(
            Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id')
        );

        if ($request->getMethod() === RequestMethod::GET->value) {
            $list = new ListResource();
            $requests = $this->em->getRepository(TrainingRequestEntity::class)->findBy([], ['createdAt' => 'DESC'], 50);
            foreach ($requests as $training) {
                $video = $this->playback->ofRequest($training);
                $list->pushData(new TrainingRequestResource($training, $video, $video === null ? null : $this->playback->summary($video)['poster_url']));
            }

            return new JsonResponse($list);
        }

        $this->validator->validateRequest($request, [
            'prompt' => 'required|string|max:4000',
            'software' => 'required|string|in:' . implode(',', array_column(TrainingSoftware::cases(), 'value')),
            'url' => 'nullable|string|max:2048|url:http,https',
            'application' => 'nullable|string|max:255',
        ]);

        /** @var object{prompt:string,software:string,url?:?string,application?:?string} */
        $payload = $request->getParsedBody();
        if ($payload->software === TrainingSoftware::WEB->value && empty($payload->url)) {
            throw new ValidationException('The address of the page is required for a website.', 'url');
        }
        if ($payload->software === TrainingSoftware::APPLICATION->value && trim((string) ($payload->application ?? '')) === '') {
            throw new ValidationException('The name of the software is required.', 'application');
        }

        $training = $this->requests->create(
            $workspace,
            $user,
            $payload->prompt,
            TrainingSoftware::from($payload->software),
            $payload->url ?? null,
            $payload->application ?? null,
        );

        return new JsonResponse(new TrainingRequestResource($training), StatusCode::CREATED);
    }
}
