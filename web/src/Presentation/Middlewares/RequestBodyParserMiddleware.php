<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Easy\Http\Message\StatusCode;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class RequestBodyParserMiddleware implements MiddlewareInterface
{
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $contentType = strtolower($request->getHeaderLine('Content-Type'));

        if (self::isSignInPost($request) && trim(explode(';', $contentType)[0]) !== 'application/json') {
            // Login CSRF: these answer without a session, so a hostile page
            // could post a form (or a no-cors fetch) to sign its visitor in to
            // another account. A JSON body cannot be sent across sites
            // without the CORS preflight this application never grants.
            return new JsonResponse(
                ['message' => 'La requête doit être envoyée au format JSON.'],
                StatusCode::UNSUPPORTED_MEDIA_TYPE,
            );
        }

        if (str_contains($contentType, 'application/json')) {
            $json = $request->getBody()->getContents();

            if ($json !== '') {
                $parsedBody = json_decode($json);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $handler->handle($request->withParsedBody($parsedBody));
                }
            }
        }

        $parsedBody = $request->getParsedBody();
        if (is_array($parsedBody)) {
            $request = $request->withParsedBody(
                json_decode(json_encode($parsedBody))
            );
        }

        return $handler->handle($request);
    }

    /** A POST to /api/auth/*, the path read the way the router reads it. */
    private static function isSignInPost(ServerRequestInterface $request): bool
    {
        $path = '/' . trim(strtolower($request->getUri()->getPath()), '/') . '/';

        return strtoupper($request->getMethod()) === 'POST'
            && str_starts_with($path, '/api/auth/');
    }
}
