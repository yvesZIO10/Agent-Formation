<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\FilmStudio;

use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Middlewares\FilmStudioMiddleware;
use Presentation\Middlewares\SecurityHeadersMiddleware;

/** The film studio of the platform (film-studio/). Not for workstations nor people: its own token, a 404 for anyone else. */
#[Middleware(ExceptionMiddleware::class)]
#[Middleware(SecurityHeadersMiddleware::class)]
#[Middleware(FilmStudioMiddleware::class)]
#[Path('/api/film-studio')]
abstract class FilmStudioApi
{
}
