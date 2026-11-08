<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\AiModels;

use Ai\Application\AiModels;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use InvalidArgumentException;

/** The models added, and a model of the catalog to add. */
#[Route(path: '/', method: RequestMethod::GET)]
#[Route(path: '/', method: RequestMethod::POST)]
class AiModelListApi extends AiModelsApi implements RequestHandlerInterface
{
    public function __construct(
        private AiModels $models,
        private Validator $validator,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === RequestMethod::GET->value) {
            return new JsonResponse(['data' => array_map(self::view(...), $this->models->all())]);
        }

        $this->validator->validateRequest($request, ['id' => 'required|string|max:191']);
        try {
            $model = $this->models->addFromCatalog((string) $request->getParsedBody()->id);
        } catch (InvalidArgumentException $e) {
            throw new ValidationException($e->getMessage(), 'id');
        }

        return new JsonResponse(self::view($model), StatusCode::CREATED);
    }
}
