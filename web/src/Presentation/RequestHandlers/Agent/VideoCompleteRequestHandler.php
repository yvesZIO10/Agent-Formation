<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\MediaAssets;
use Agent\Application\MediaConflict;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Every part is sent: the storage assembles them, the platform checks the
 * size it was told, and the video waits for the media worker. Asking twice
 * changes nothing. The parts are read from the storage, not from the body.
 */
#[Route(path: '/runs/[uuid:id]/video/complete', method: RequestMethod::POST)]
class VideoCompleteRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private MediaAssets $media,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->media->ofRun($this->ownRun($this->em, $request)) ?? throw new NotFoundException(param: 'id');
        try {
            $this->media->complete($asset);
        } catch (MediaConflict $conflict) {
            throw new HttpException(message: $conflict->getMessage(), statusCode: StatusCode::CONFLICT, errorCode: $conflict->reason);
        }

        return new JsonResponse(['asset_id' => (string) $asset->getId(), 'status' => $asset->getStatus()]);
    }
}
