<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Infrastructure\Services\CostCalculator;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Services\DocumentTemplates;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The document templates (e15), each with what filling it should cost with
 * the chat's model: the agent reads the page and the folder, then writes the
 * parts, a few rounds of tools. An estimate, said before anything runs.
 */
#[Route(path: '/templates', method: RequestMethod::GET)]
class ListDocumentTemplatesRequestHandler extends EditorApi implements RequestHandlerInterface
{
    /** What a fill reads (the page, the folder's context) and how many tool rounds it takes, roughly. */
    private const READ_CHARACTERS = 12000;
    private const TOOL_ROUNDS = 3;

    public function __construct(
        private DocumentTemplates $templates,
        private CostCalculator $costs,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $model = trim((string) ($request->getQueryParams()['model'] ?? ''));
        $estimate = $model !== ''
            ? (float) $this->costs->estimateChat($model, self::READ_CHARACTERS, self::TOOL_ROUNDS)->value
            : null;

        return new JsonResponse([
            'object' => 'list',
            'data' => array_map(fn (array $template): array => $template + [
                'estimate' => $template['instruction'] !== '' && $estimate !== null ? round($estimate, 2) : null,
            ], $this->templates->all()),
        ]);
    }
}
