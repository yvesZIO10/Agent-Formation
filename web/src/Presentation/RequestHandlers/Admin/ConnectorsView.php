<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Preset\Infrastructure\Services\SeedSourceRegistry;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Crypto\EncrypterInterface;

/**
 * The connectors list. Warns when there is no encryption key, without which
 * no member can connect, and links to the catalogue's Starter content set
 * when a plugin provides one.
 */
#[Route(path: '/connectors', method: RequestMethod::GET)]
class ConnectorsView extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private EncrypterInterface $encrypter,
        private SeedSourceRegistry $seedSources,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/admin/connectors.twig', [
            'encryption_available' => $this->encrypter->isAvailable(),
            'has_seed_set' => $this->seedSources->get('connectors') !== null,
        ]);
    }
}
