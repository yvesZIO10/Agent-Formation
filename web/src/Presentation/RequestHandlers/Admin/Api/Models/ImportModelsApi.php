<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Models;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelRegistry;

#[Route(path: '/import', method: RequestMethod::POST)]
class ImportModelsApi extends ModelsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private ModelRegistry $registry
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->registry->import();
        return new EmptyResponse();
    }
}
