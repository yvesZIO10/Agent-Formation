<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\MediaAssets;
use Agent\Application\MediaConflict;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The video of this workstation's recording. POST announces it (size, SHA-256,
 * duration, chapters) and starts the upload; GET says which parts the storage
 * holds and signs a link for each missing one: that is how an upload resumes.
 */
#[Route(path: '/runs/[uuid:id]/video', method: RequestMethod::POST)]
#[Route(path: '/runs/[uuid:id]/video', method: RequestMethod::GET)]
class VideoRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private MediaAssets $media,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);
        if (!$this->media->isAvailable()) {
            throw new HttpException(message: 'The video storage is not configured.', statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'media_unavailable');
        }

        if ($request->getMethod() === RequestMethod::GET->value) {
            $asset = $this->media->ofRun($run) ?? throw new NotFoundException(param: 'id');

            return new JsonResponse($this->media->progress($asset));
        }

        $body = $this->payload($request);
        try {
            $asset = $this->media->start(
                $run,
                is_int($body['size'] ?? null) ? $body['size'] : 0,
                is_string($body['sha256'] ?? null) ? $body['sha256'] : '',
                is_int($body['duration_ms'] ?? null) ? $body['duration_ms'] : 0,
                $body['chapters'] ?? [],
                $body['captures'] ?? null,
            );
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_video');
        } catch (MediaConflict $conflict) {
            throw new HttpException(message: $conflict->getMessage(), statusCode: StatusCode::CONFLICT, errorCode: $conflict->reason);
        }

        return new JsonResponse($this->media->progress($asset), StatusCode::CREATED);
    }
}
