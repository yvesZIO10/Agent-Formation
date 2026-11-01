<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Installation;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Preset\Infrastructure\Services\SeedCatalog;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * What the wizard offers to import.
 *
 * Reads the catalog, not the importer: the wizard asks on the step before the
 * database credentials are written, when there is no EntityManager for the
 * importer to be built with.
 */
#[Route(path: '/seeds', method: RequestMethod::GET)]
class SeedsApi extends InstallationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private SeedCatalog $catalog
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse(['data' => $this->catalog->sets()]);
    }
}
