<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Contacts;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\WorkFolderContactResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use WorkFolder\Domain\Exceptions\WorkFolderContactNotFoundException;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/[uuid:contact_id]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:contact_id]', method: RequestMethod::POST)]
class UpdateWorkFolderContactRequestHandler extends WorkFolderContactsApi implements RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderContactRepositoryInterface $contacts
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'name' => 'string',
            'email' => 'sometimes|nullable|string',
            'phone' => 'sometimes|nullable|string',
            'role' => 'sometimes|nullable|string',
            'notes' => 'sometimes|nullable|string',
            'is_primary' => 'boolean',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $contact = $this->findContact($request);

        if (!$contact->getFolder()->getId()->equals($folder->getId())) {
            throw new NotFoundException(param: 'contact_id');
        }

        $payload = (object) $request->getParsedBody();

        if (property_exists($payload, 'name') && $payload->name) {
            $contact->setName($payload->name);
        }

        if (property_exists($payload, 'email')) {
            $contact->setEmail($payload->email ?: null);
        }

        if (property_exists($payload, 'phone')) {
            $contact->setPhone($payload->phone ?: null);
        }

        if (property_exists($payload, 'role')) {
            $contact->setRole($payload->role ?: null);
        }

        if (property_exists($payload, 'notes')) {
            $contact->setNotes($payload->notes ?: null);
        }

        if (property_exists($payload, 'is_primary')) {
            $contact->setIsPrimary((bool) $payload->is_primary);
        }

        $this->contacts->flush();

        return new JsonResponse(new WorkFolderContactResource($contact));
    }

    private function findContact(ServerRequestInterface $request): \WorkFolder\Domain\Entities\WorkFolderContactEntity
    {
        try {
            return $this->contacts->ofId(new Id((string) $request->getAttribute('contact_id')));
        } catch (WorkFolderContactNotFoundException $th) {
            throw new NotFoundException(param: 'contact_id', previous: $th);
        }
    }
}
