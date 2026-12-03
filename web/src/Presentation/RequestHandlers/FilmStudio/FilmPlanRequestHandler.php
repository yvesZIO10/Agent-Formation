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

/**
 * What the studio says while it holds a film: its scenario, written (`plan`), which then waits for its creator; or
 * where it is (`progress`), shown to the creator. A 404 on `progress` tells the studio the film is no longer its own
 * (cancelled by its creator): it stops.
 */
#[Route(path: '/jobs/[uuid:id]/[plan|progress:what]', method: RequestMethod::POST)]
class FilmPlanRequestHandler extends FilmStudioApi implements RequestHandlerInterface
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
        try {
            $request->getAttribute('what') === 'plan' ? $this->films->planned($film, $body) : $this->films->progress($film, $body);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_plan');
        }

        return new JsonResponse(['stage' => FilmJobs::stage($film)]);
    }
}
