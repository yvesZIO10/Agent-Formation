<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\FilmStudio;

use Agent\Application\FilmJobs;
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

/** The end of a film: it is in the storage (`complete`), the media worker prepares it; or why not (`fail`). */
#[Route(path: '/jobs/[uuid:id]/[complete|fail:result]', method: RequestMethod::POST)]
class FilmResultRequestHandler extends FilmStudioApi implements RequestHandlerInterface
{
    private const MAX_JSON_BYTES = 1024 * 1024;

    public function __construct(private FilmJobs $films)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $text = (string) $request->getBody();
        $body = strlen($text) > self::MAX_JSON_BYTES ? null : json_decode($text, true);
        $body = is_array($body) ? $body : [];
        $film = $this->films->find((string) $request->getAttribute('id')) ?? throw new NotFoundException(param: 'id');
        if ($request->getAttribute('result') === 'fail') {
            $this->films->fail($film, mb_substr(is_string($body['reason'] ?? null) ? $body['reason'] : "erreur de l'atelier de films", 0, 300), ($body['interrupted'] ?? false) === true);

            return new JsonResponse(['status' => $film->getStatus()]);
        }
        try {
            $this->films->complete($film, $body);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_result');
        }

        return new JsonResponse(['status' => $film->getStatus()]);
    }
}
