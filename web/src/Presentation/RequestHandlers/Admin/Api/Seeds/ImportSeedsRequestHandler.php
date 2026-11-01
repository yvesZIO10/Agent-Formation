<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Seeds;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Preset\Infrastructure\Services\SeedImporter;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Imports one set.
 *
 * One per request on purpose: importing the image templates uploads a preview
 * for each of them, and three sets in a single request would not reliably
 * finish before the server gave up. The admin page calls this in sequence and
 * shows progress as it goes.
 */
#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/import', method: RequestMethod::POST)]
class ImportSeedsRequestHandler extends SeedApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private SeedImporter $importer,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'set' => 'required|string',
            'ids' => 'array',
        ]);

        $payload = (object) $request->getParsedBody();

        // Importing all 39 image templates means 39 CDN uploads.
        ini_set('max_execution_time', '0');

        // Present when the admin picked entries out of the set; absent means
        // the whole set.
        $ids = isset($payload->ids) && is_array($payload->ids)
            ? array_map('strval', $payload->ids)
            : null;

        try {
            $result = $this->importer->import((string) $payload->set, $ids);
        } catch (InvalidArgumentException $th) {
            // An unknown set, or an artwork file the store refused: the
            // detail stays in `previous` for the logs.
            throw new UnprocessableEntityException(
                'This set could not be imported.',
                param: 'set',
                previous: $th
            );
        }

        // With the refreshed set and which of its entries are now here
        // alongside it, the pages update from this response instead of
        // re-fetching the whole list.
        return new JsonResponse([
            'data' => $result + [
                'set' => $this->importer->set((string) $payload->set),
                'imported' => $this->importer->importedEntryIds((string) $payload->set),
            ],
        ]);
    }
}
