<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\MediaWorker;

use Agent\Application\MediaJobs;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The end of a job: what the worker made (`complete`), the video is ready to
 * play; or why it could not (`fail`), another try comes until the last.
 */
#[Route(path: '/jobs/[uuid:id]/[complete|fail:result]', method: RequestMethod::POST)]
class JobResultRequestHandler extends MediaWorkerApi implements RequestHandlerInterface
{
    public function __construct(private MediaJobs $jobs)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $asset = $this->job($this->jobs, $request);
        $body = $this->payload($request);
        if ($request->getAttribute('result') === 'fail') {
            $this->jobs->fail($asset, mb_substr(is_string($body['reason'] ?? null) ? $body['reason'] : 'Erreur du préparateur de vidéos.', 0, 300));

            return new JsonResponse(['status' => $asset->getStatus()]);
        }
        try {
            $this->jobs->complete($asset, $body);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_result');
        }

        return new JsonResponse(['status' => $asset->getStatus()]);
    }
}
