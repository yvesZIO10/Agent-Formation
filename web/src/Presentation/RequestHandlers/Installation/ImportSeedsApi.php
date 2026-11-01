<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Installation;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Response\JsonResponse;
use Preset\Infrastructure\Services\SeedImporter;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/**
 * One set per request.
 *
 * The wizard calls this once per checked box rather than handing over the
 * whole list: importing the image templates uploads a preview for each of
 * them, and the three sets together would not reliably finish inside a
 * request timeout.
 */
#[Route(path: '/seeds/import', method: RequestMethod::POST)]
#[Route(path: '/presets/import', method: RequestMethod::POST)]
class ImportSeedsApi extends InstallationApi implements
    RequestHandlerInterface
{
    public function __construct(
        private SeedImporter $importer
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = (object) ($request->getParsedBody() ?? []);

        // The image and video templates upload their artwork as they go.
        ini_set('max_execution_time', '0');

        // No set named: import everything. That is what the legacy
        // /presets/import route meant, and what it must keep meaning.
        $keys = isset($payload->set) && $payload->set !== ''
            ? [(string) $payload->set]
            : $this->importer->keys();

        $results = [];

        try {
            foreach ($keys as $key) {
                $results[$key] = $this->importer->import($key);
            }
        } catch (Throwable $th) {
            throw new UnprocessableEntityException(
                'The templates could not be imported.',
                previous: $th
            );
        }

        return new JsonResponse(['data' => $results]);
    }
}
