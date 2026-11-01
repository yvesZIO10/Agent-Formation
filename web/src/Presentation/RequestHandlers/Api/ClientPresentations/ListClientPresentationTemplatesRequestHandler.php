<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use ClientPresentation\Application\Services\ClientPresentationTemplateCatalog;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/templates', method: RequestMethod::GET)]
class ListClientPresentationTemplatesRequestHandler extends ClientPresentationsApi implements RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationTemplateCatalog $templates
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new JsonResponse([
            'object' => 'client_presentation_template_list',
            'data' => array_map(static fn (array $template): array => [
                'key' => $template['key'],
                'title' => $template['title'],
                'description' => $template['description'],
                'icon' => $template['icon'],
            ], $this->templates->all()),
        ]);
    }
}
