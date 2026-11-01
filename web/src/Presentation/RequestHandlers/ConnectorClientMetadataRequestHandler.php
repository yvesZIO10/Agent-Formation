<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Mcp\Infrastructure\OAuth\ClientMetadata;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * This site's OAuth client metadata document. Its URL is the client ID the
 * site signs in to connectors with, so authorization servers fetch it
 * without any session -- it must stay public.
 */
#[Route(path: ClientMetadata::DOCUMENT_PATH, method: RequestMethod::GET)]
class ConnectorClientMetadataRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private ClientMetadata $metadata,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return (new JsonResponse($this->metadata->document()))
            ->withHeader('Cache-Control', 'public, max-age=3600');
    }
}
