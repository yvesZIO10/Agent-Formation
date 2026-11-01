<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Preset\Infrastructure\Services\SeedImporter;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * One starter content set: what it holds, and which of it to import.
 *
 * Server-rendered with its entries, like the Starter content page itself, so
 * there is nothing to fetch once it arrives.
 */
#[Route(path: '/settings/seeds/[:key]', method: RequestMethod::GET)]
class SeedSetView extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private SeedImporter $importer,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $key = (string) $request->getAttribute('key');
        $set = $this->importer->set($key);

        if (!$set) {
            return new RedirectResponse('/admin/settings/seeds');
        }

        return new ViewResponse(
            '/templates/admin/settings/seed.twig',
            [
                'set' => $set,
                'entries' => $this->importer->entries($key),
            ]
        );
    }
}
