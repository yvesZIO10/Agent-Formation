<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\AiModels;

use Ai\Domain\Entities\AiModelEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * One model: its label, description, efforts offered, on or off. Claude and
 * OpenAI can be turned off, not removed; a model of OpenRouter can be removed.
 */
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]', method: RequestMethod::DELETE)]
class AiModelApi extends AiModelsApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private Validator $validator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $model = $this->em->find(AiModelEntity::class, new Id($request->getAttribute('id')));
        if (!$model instanceof AiModelEntity) {
            throw new NotFoundException(param: 'id');
        }

        if ($request->getMethod() === RequestMethod::DELETE->value) {
            if ($model->getProvider() !== 'openrouter') {
                throw new ValidationException('Claude and OpenAI can be turned off, not removed.', 'id');
            }
            $this->em->remove($model);

            return new EmptyResponse();
        }

        $this->validator->validateRequest($request, [
            'label' => 'nullable|string|max:200',
            'description' => 'nullable|string|max:2000',
            'enabled' => 'nullable|boolean',
            'efforts' => 'nullable|array',
            'efforts.*' => 'string|in:none,minimal,low,medium,high,xhigh,max',
            'default_effort' => 'nullable|string|in:none,minimal,low,medium,high,xhigh,max',
            'position' => 'nullable|integer',
            'plans' => 'nullable|array',
            'plans.*' => 'string|uuid',
        ]);
        $body = $request->getParsedBody();
        $model->configure(
            isset($body->label) ? (string) $body->label : null,
            isset($body->description) ? (string) $body->description : null,
            isset($body->enabled) ? (bool) $body->enabled : null,
            isset($body->efforts) ? array_values(array_map('strval', (array) $body->efforts)) : null,
            isset($body->default_effort) ? (string) $body->default_effort : null,
            isset($body->position) ? (int) $body->position : null,
        );

        if (property_exists($body, 'plans')) {
            $model->offerTo($body->plans === null ? null : array_map('strval', (array) $body->plans));
        }

        return new JsonResponse(self::view($model));
    }
}
