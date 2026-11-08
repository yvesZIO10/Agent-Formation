<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\ScenarioPreviews;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The reduced screen after one rehearsed step, a PNG body. Only while the run
 * is going, only for this workstation's run; the store encrypts it.
 */
#[Route(path: '/runs/[uuid:id]/previews/[i:step]', method: RequestMethod::PUT)]
class PreviewRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    private const MAX_STEP = 100;

    public function __construct(
        private EntityManagerInterface $em,
        private ScenarioPreviews $previews,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);
        $step = (int) $request->getAttribute('step');

        if (!$run->isRunning()) {
            throw new HttpException(message: 'This run is over.', statusCode: StatusCode::CONFLICT, errorCode: 'run_finished');
        }
        if ($step < 1 || $step > self::MAX_STEP) {
            throw new HttpException(message: 'Unknown step.', statusCode: StatusCode::BAD_REQUEST, param: 'step');
        }

        $png = $this->body($request, ScenarioPreviews::MAX_BYTES);
        // The signature of the format, not the declared type: nothing else is kept.
        if (!str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            throw new HttpException(message: 'A preview is a PNG image.', statusCode: StatusCode::UNSUPPORTED_MEDIA_TYPE, errorCode: 'not_png');
        }

        $this->previews->store($run, $step, $png);

        return new EmptyResponse(StatusCode::CREATED);
    }
}
