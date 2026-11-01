<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Presets;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Preset\Application\Commands\DeletePresetCommand;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;

#[Route(path: '/', method: RequestMethod::DELETE)]
class DeletePresetsRequestHandler extends PresetApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
    ) {}

    /**
     * @throws NoHandlerFoundException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $ids = $this->normalizeIds($request);

        foreach ($ids as $id) {
            try {
                $this->dispatcher->dispatch(new DeletePresetCommand($id));
            } catch (PresetNotFoundException $th) {
                throw new NotFoundException(
                    param: 'id',
                    previous: $th
                );
            }
        }

        return new EmptyResponse();
    }

    /**
     * @return array<int,string>
     */
    private function normalizeIds(ServerRequestInterface $request): array
    {
        $payload = $request->getParsedBody();
        $payload = is_array($payload) ? $payload : (array) $payload;
        $ids = $payload['ids'] ?? null;

        if (!is_array($ids) || $ids === []) {
            throw new HttpException(
                message: 'At least one template is required',
                statusCode: StatusCode::BAD_REQUEST,
                param: 'ids'
            );
        }

        $normalized = [];

        foreach ($ids as $id) {
            if (!is_string($id) || trim($id) === '') {
                throw new HttpException(
                    message: 'Template id is required',
                    statusCode: StatusCode::BAD_REQUEST,
                    param: 'ids'
                );
            }

            $normalized[trim($id)] = trim($id);
        }

        return array_values($normalized);
    }
}
