<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rag\Application\Services\RagControlPlaneService;

#[Route(path: '/settings/pinecone', method: RequestMethod::GET)]
final class PineconeSettingsView extends AbstractAdminViewRequestHandler implements RequestHandlerInterface
{
    public function __construct(private RagControlPlaneService $controlPlane)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new ViewResponse('/templates/admin/settings/pinecone.twig', [
            'pinecone' => $this->controlPlane->platformStatus(),
            // What applies when an admin field is left empty (t03, lot 3).
            'server_settings' => [
                'min_score' => (string) env('PINECONE_MIN_SCORE', ''),
                'internal_models' => (string) env('INTERNAL_KNOWLEDGE_MODELS', ''),
            ],
        ]);
    }
}
