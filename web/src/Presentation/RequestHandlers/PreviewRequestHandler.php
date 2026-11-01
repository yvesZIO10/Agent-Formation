<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Plugin\Infrastructure\ThemePreviewResolver;
use Presentation\Cookies\PreviewCookie;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ViewMiddleware;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Middleware(ViewMiddleware::class)]
#[Route(path: '/preview', method: RequestMethod::GET)]
class PreviewRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private ThemePreviewResolver $themePreviewResolver,
    ) {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    public function handle(
        ServerRequestInterface $request
    ): ResponseInterface {
        $resp = new RedirectResponse('/');

        $theme = $request->getQueryParams()['theme'] ?? null;

        if (is_string($theme) && $theme !== '') {
            if ($this->themePreviewResolver->resolve($theme) === null) {
                throw new HttpException(
                    'Invalid theme preview.',
                    \Easy\Http\Message\StatusCode::BAD_REQUEST,
                    'theme'
                );
            }

            $cookie = new PreviewCookie($theme);
            $resp = $resp->withHeader('Set-Cookie', $cookie->toHeaderValue());
        }

        return $resp;
    }
}
