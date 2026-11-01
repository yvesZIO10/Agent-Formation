<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebMonitors;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Watch\Application\Migration\LegacyWebMonitorFacade;

#[Route(path: '/[uuid:monitor_id]', method: RequestMethod::PATCH)]
final class UpdateWorkFolderWebMonitorRequestHandler extends WorkFolderWebMonitorsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private LegacyWebMonitorFacade $facade,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'status' => 'string',
            'frequency_minutes' => 'integer',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $monitor = $this->facade->find(new Id((string) $request->getAttribute('monitor_id')));
        if ($monitor === null) {
            throw new NotFoundException(param: 'monitor_id');
        }

        if (!$monitor->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'monitor_id');
        }

        $payload = (array) $request->getParsedBody();
        try {
            $monitor = $this->facade->update(
                $monitor,
                array_key_exists('frequency_minutes', $payload) ? (int) $payload['frequency_minutes'] : null,
                array_key_exists('status', $payload) ? (string) $payload['status'] : null,
            );
        } catch (\InvalidArgumentException $exception) {
            throw new HttpException(
                'The Watch configuration is invalid.',
                StatusCode::UNPROCESSABLE_ENTITY,
                previous: $exception,
                errorCode: 'watch_invalid_configuration',
            );
        }
        return new JsonResponse($this->facade->payload($monitor));
    }
}
