<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Contacts;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Exceptions\WorkFolderContactNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:contact_id]', method: RequestMethod::DELETE)]
class DeleteWorkFolderContactRequestHandler extends WorkFolderContactsApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderContactRepositoryInterface $contacts
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_DELETE);

        try {
            $contact = $this->contacts->ofId(new Id((string) $request->getAttribute('contact_id')));
        } catch (WorkFolderContactNotFoundException $th) {
            throw new NotFoundException(param: 'contact_id', previous: $th);
        }

        if (!$contact->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'contact_id');
        }

        $this->contacts->remove($contact)->flush();

        return new JsonResponse(['deleted' => true]);
    }
}
