<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebMonitors;

use Ai\Application\Services\WebIngestionService;
use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Watch\Application\Migration\LegacyWebMonitorFacade;
use Watch\Application\Services\WatchQuotaExceededException;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::POST)]
final class CreateWorkFolderWebMonitorRequestHandler extends WorkFolderWebMonitorsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private LegacyWebMonitorFacade $facade,
        private WebIngestionService $ingestion,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'url' => 'required|url',
            'title' => 'string',
            'frequency_minutes' => 'integer',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (array) $request->getParsedBody();

        try {
            $watch = $this->facade->create(
                $folder,
                $user,
                (string) $payload['url'],
                trim((string) ($payload['title'] ?? '')) ?: null,
                max(15, min((int) ($payload['frequency_minutes'] ?? 1440), 43200)),
            );
        } catch (WatchQuotaExceededException $exception) {
            throw new HttpException(
                'The watch limit for this plan has been reached.',
                StatusCode::TOO_MANY_REQUESTS,
                previous: $exception,
                errorCode: $exception->quotaCode,
                details: $exception->details(),
            );
        } catch (InvalidArgumentException | DomainException $exception) {
            throw new HttpException(
                'The Watch configuration is invalid.',
                StatusCode::UNPROCESSABLE_ENTITY,
                previous: $exception,
                errorCode: 'watch_invalid_configuration',
            );
        }

        $initialResults = [];
        if (($payload['save_initial_source'] ?? true) !== false) {
            $initialResults = $this->ingestion->importUrls($folder, $user, [(string) $payload['url']], [
                'origin' => 'watch',
                'watch_id' => (string) $watch->getId(),
            ]);
        }

        return new JsonResponse([
            'monitor' => $this->facade->payload($watch),
            'initial_sources' => $initialResults,
        ], StatusCode::CREATED);
    }
}
