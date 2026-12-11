<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\FilmStudio;

use Agent\Application\FilmJobs;
use Billing\Domain\Exceptions\InsufficientCreditsException;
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
use Throwable;

/**
 * A drawing for the film the studio is making, by the image generator of the platform: the studio has none of its
 * own, and the key of the generator never leaves the platform.
 */
#[Route(path: '/jobs/[uuid:id]/image', method: RequestMethod::POST)]
class FilmImageRequestHandler extends FilmStudioApi implements RequestHandlerInterface
{
    /** A prompt and up to six references of 8 MB, in base64. */
    private const MAX_JSON_BYTES = 70 * 1024 * 1024;

    public function __construct(private FilmJobs $films)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $text = (string) $request->getBody();
        $body = strlen($text) > self::MAX_JSON_BYTES ? null : json_decode($text, true);
        $film = $this->films->find((string) $request->getAttribute('id')) ?? throw new NotFoundException(param: 'id');
        try {
            return new JsonResponse($this->films->image($film, is_array($body) ? $body : []));
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_image');
        } catch (InsufficientCreditsException $empty) {
            // The company of the film has no credit left: a plain 402, as for anyone (ExceptionMiddleware).
            throw $empty;
        } catch (Throwable $provider) {
            // What the generator answered (no credit, refused prompt): the studio reads it and decides.
            throw new HttpException(message: mb_substr($provider->getMessage(), 0, 300), statusCode: StatusCode::BAD_GATEWAY, errorCode: 'image_failed');
        }
    }
}
