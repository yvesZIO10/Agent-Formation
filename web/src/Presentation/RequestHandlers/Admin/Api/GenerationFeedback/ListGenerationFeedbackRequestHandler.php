<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\GenerationFeedback;

use Ai\Domain\ValueObjects\GenerationFeedbackSentiment;
use Ai\Domain\ValueObjects\GenerationFeedbackStatus;
use Ai\Infrastructure\Repositories\DoctrineOrm\GenerationFeedbackRepository;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Admin\Api\GenerationFeedbackResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/', method: RequestMethod::GET)]
/** @SuppressWarnings(PHPMD.StaticAccess) */
final class ListGenerationFeedbackRequestHandler extends GenerationFeedbackApi implements RequestHandlerInterface
{
    public function __construct(private GenerationFeedbackRepository $feedback)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();
        $status = $this->status($params['status'] ?? null);
        $sentiment = $this->sentiment($params['sentiment'] ?? null);
        $query = isset($params['query']) ? (string) $params['query'] : null;
        $limit = max(1, min(100, (int) ($params['limit'] ?? 50)));
        $offset = max(0, (int) ($params['offset'] ?? 0));

        $items = $this->feedback->listForTriage(
            $status,
            $sentiment,
            $query,
            $limit,
            $offset,
        );

        return new JsonResponse([
            'data' => array_map(
                static fn($item): GenerationFeedbackResource => new GenerationFeedbackResource($item),
                $items,
            ),
            'total' => $this->feedback->countForTriage($status, $sentiment, $query),
            'summary' => $this->feedback->statusSummary(),
        ], headers: ['Cache-Control' => 'no-store, private']);
    }

    private function status(mixed $value): ?GenerationFeedbackStatus
    {
        if ($value === null || $value === '') {
            return null;
        }

        return GenerationFeedbackStatus::tryFrom((string) $value)
            ?? throw new ValidationException('Invalid feedback status.', 'status');
    }

    private function sentiment(mixed $value): ?GenerationFeedbackSentiment
    {
        if ($value === null || $value === '') {
            return null;
        }

        return GenerationFeedbackSentiment::tryFrom((string) $value)
            ?? throw new ValidationException('Invalid feedback sentiment.', 'sentiment');
    }
}
