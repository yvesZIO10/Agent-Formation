<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebImport;

use Ai\Application\Services\WebImportFeatureGate;
use Ai\Application\Services\WebIngestionService;
use Ai\Infrastructure\Services\WebResearch\WebResearchRequestException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/preview', method: RequestMethod::POST)]
final class PreviewWorkFolderWebImportRequestHandler extends WorkFolderWebImportApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WebIngestionService $ingestion,
        private WebImportFeatureGate $feature,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'url' => 'required|url',
            'search' => 'string',
            'limit' => 'integer',
        ]);

        // Mapping a site calls the provider and now bills the workspace for it,
        // so it takes the permission of the operation it belongs to rather than
        // the one its name suggests: a read-only member must not be able to
        // spend credits.
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $this->feature->assertEnabled($folder->getWorkspace());
        $payload = (array) $request->getParsedBody();
        $idempotencyKey = $this->idempotencyKey($request);
        $payload['idempotency_key'] = $idempotencyKey;

        try {
            return (new JsonResponse([
                ...$this->ingestion->preview(
                    (string) $payload['url'],
                    $payload,
                    $folder,
                ),
                'idempotency_key' => $idempotencyKey,
            ]))->withHeader('Idempotency-Key', $idempotencyKey);
        } catch (WebResearchRequestException $exception) {
            throw new HttpException(
                'The Web preview could not be completed.',
                StatusCode::UNPROCESSABLE_ENTITY,
                previous: $exception,
                errorCode: 'web_provider_error',
            );
        }
    }
}
