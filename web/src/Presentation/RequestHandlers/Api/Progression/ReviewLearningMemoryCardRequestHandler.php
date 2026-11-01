<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\LearningMemoryCardResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Progression\Application\Services\MemoryCardService;
use Progression\Domain\Repositories\LearningMemoryCardRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[uuid:card_id]/reviews', method: RequestMethod::POST)]
class ReviewLearningMemoryCardRequestHandler extends ProgressionMemoryCardsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private LearningMemoryCardRepositoryInterface $memoryCards,
        private MemoryCardService $service
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'mastery_score' => 'required|integer|min:0|max:100',
        ]);

        $card = $this->findLearningMemoryCard($request, $this->memoryCards, 'card_id', Permission::PROGRESSION_EDIT);
        $payload = (object) $request->getParsedBody();

        return new JsonResponse(new LearningMemoryCardResource(
            $this->service->review($card, (int) $payload->mastery_score)
        ));
    }
}
