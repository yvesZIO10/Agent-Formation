<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Models;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Exceptions\HttpException;
use Presentation\Response\EmptyResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelRegistry;

#[Route(path: '/', method: RequestMethod::DELETE)]
class DeleteModelApi extends ModelsApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private ModelRegistry $registry
    ) {}

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();
        $directory = $this->registry['directory'];

        $found = false;

        foreach ($directory as &$service) {
            if ($service['key'] !== $payload->service) {
                continue;
            }

            foreach ($service['models'] as $index => $model) {
                if ($model['key'] !== $payload->model) {
                    continue;
                }

                if (empty($model['custom'])) {
                    throw new HttpException(
                        message: 'Only custom models can be deleted',
                        statusCode: StatusCode::FORBIDDEN,
                        param: 'model'
                    );
                }

                array_splice($service['models'], $index, 1);
                $found = true;
                break;
            }

            break;
        }

        if (!$found) {
            throw new HttpException(
                message: 'Model not found',
                statusCode: StatusCode::NOT_FOUND,
                param: 'model'
            );
        }

        $this->registry['directory'] = $directory;
        $this->registry->save();

        return new EmptyResponse();
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'service' => 'string|required',
            'model' => 'string|required',
        ]);
    }
}
