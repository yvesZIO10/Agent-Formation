<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\AiModels;

use Ai\Application\AiModels;
use Ai\Application\ClaudeCatalog;
use Ai\Application\OpenAiCatalog;
use Ai\Infrastructure\OpenRouterCatalog;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Throwable;

/**
 * The catalog of OpenRouter, searched: name, author, id, type. POST reads it
 * again from OpenRouter and refreshes the facts of the models added, Claude's
 * from Anthropic and GPT's from OpenAI.
 */
#[Route(path: '/catalog', method: RequestMethod::GET)]
#[Route(path: '/catalog', method: RequestMethod::POST)]
class AiCatalogApi extends AiModelsApi implements RequestHandlerInterface
{
    public function __construct(
        private OpenRouterCatalog $catalog,
        private AiModels $models,
        private ClaudeCatalog $claude,
        private OpenAiCatalog $openAi,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            if ($request->getMethod() === RequestMethod::POST->value) {
                $this->catalog->all(refresh: true);
                $this->models->refreshFromCatalog();
                foreach ([$this->claude, $this->openAi] as $own) {
                    try {
                        $own->sync();
                    } catch (Throwable $e) {
                        // Without a key, or its provider away: the catalog of OpenRouter is still read; the cron tries again.
                        error_log($own::class . ': ' . $e->getMessage());
                    }
                }
            }
            $query = $request->getQueryParams();
            $found = $this->catalog->search(
                (string) ($query['q'] ?? ''),
                (string) ($query['type'] ?? ''),
                (int) ($query['offset'] ?? 0),
                (int) ($query['limit'] ?? 50),
            );
        } catch (RuntimeException $e) {
            throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'catalog_unavailable');
        }
        $added = [];
        foreach ($this->models->all() as $model) {
            if ($model->getProvider() === 'openrouter') {
                $added[$model->getModelKey()] = (string) $model->getId();
            }
        }

        return new JsonResponse([
            'data' => array_map(static fn(array $m): array => [...$m, 'added' => $added[$m['id']] ?? null], $found['items']),
            'total' => $found['total'],
            'fetched_at' => $this->catalog->all()['fetched_at'],
        ]);
    }
}
