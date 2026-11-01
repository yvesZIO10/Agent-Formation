<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Application\Services\BrandLoraTraining;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderBrandKit;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The models trained on a client's product or character (t13): their state, read
 * again from fal on each look, and the start of a new training from the kit's photos.
 */
#[Route(path: '/[uuid:id]/brand-loras', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/brand-loras', method: RequestMethod::POST)]
class BrandLorasRequestHandler extends WorkFoldersApi implements RequestHandlerInterface
{
    use FindsWorkFolder;

    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private BrandLoraTraining $training,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'id', Permission::WORK_FOLDER_EDIT);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $created = null;

        if ($request->getMethod() === RequestMethod::POST->value) {
            $this->validator->validateRequest($request, [
                'name' => 'required|string|max:80',
                'trigger' => 'required|string|max:40',
                'files' => 'required|array',
            ]);
            $body = (array) $request->getParsedBody();
            try {
                $created = $this->training->start($workspace, $folder, (string) $body['name'], (string) $body['trigger'], array_map('strval', (array) $body['files']));
            } catch (DomainException $error) {
                throw new ValidationException(\WorkFolder\Application\Services\BrandLoraTraining::explain($error), 'files');
            }
        } else {
            $this->training->refresh($workspace, $folder);
        }

        $loras = WorkFolderBrandKit::forScreen($folder->getBrandKit())['loras'];

        return new JsonResponse(['object' => 'brand_loras', 'estimate' => $this->training->estimate(), 'data' => $loras]
            + ($created ? ['created' => $created['id']] : []), $created ? StatusCode::CREATED : StatusCode::OK);
    }
}
