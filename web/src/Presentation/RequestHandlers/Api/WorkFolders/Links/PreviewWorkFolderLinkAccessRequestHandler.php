<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Links;

use Access\Application\Services\WorkFolderLinkAccessService;
use Access\Infrastructure\AccessResourceResolver;
use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use WorkFolder\Domain\ValueObjects\WorkFolderLinkType;

#[Route(path: '/access-preview', method: RequestMethod::POST)]
final class PreviewWorkFolderLinkAccessRequestHandler extends WorkFolderLinksApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private AccessResourceResolver $resolver,
        private WorkFolderLinkAccessService $linkAccess,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'type' => 'required|string|in:library_item,conversation,source,assistant,file,'
                . 'preset,canvas,voice,client_presentation',
            'resource_id' => 'required|uuid',
        ]);
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $payload = (array) $request->getParsedBody();
        $type = WorkFolderLinkType::from((string) $payload['type']);

        try {
            $target = $this->resolver->resolve($type->resourceType(), new Id((string) $payload['resource_id']));
            $preview = $this->linkAccess->preview($user, $folder, $type->resourceType(), $target);
        } catch (DomainException $exception) {
            throw new ValidationException(
                'Linked object was not found.',
                'resource_id',
                previous: $exception,
            );
        }

        return new JsonResponse($preview);
    }
}
