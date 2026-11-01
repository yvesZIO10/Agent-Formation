<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Contacts;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\WorkFolderContactResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use WorkFolder\Domain\Entities\WorkFolderContactEntity;
use WorkFolder\Domain\Repositories\WorkFolderContactRepositoryInterface;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateWorkFolderContactRequestHandler extends WorkFolderContactsApi implements RequestHandlerInterface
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
            'name' => 'required|string',
            'email' => 'sometimes|nullable|string',
            'phone' => 'sometimes|nullable|string',
            'role' => 'sometimes|nullable|string',
            'notes' => 'sometimes|nullable|string',
            'is_primary' => 'boolean',
        ]);

        $folder = $this->findWorkFolder($request, $this->folders, 'folder_id', Permission::WORK_FOLDER_EDIT);
        $payload = (object) $request->getParsedBody();
        $contact = new WorkFolderContactEntity($folder, $payload->name);
        $contact
            ->setEmail(property_exists($payload, 'email') ? ($payload->email ?: null) : null)
            ->setPhone(property_exists($payload, 'phone') ? ($payload->phone ?: null) : null)
            ->setRole(property_exists($payload, 'role') ? ($payload->role ?: null) : null)
            ->setNotes(property_exists($payload, 'notes') ? ($payload->notes ?: null) : null)
            ->setIsPrimary((bool) ($payload->is_primary ?? false));

        $this->contacts->add($contact)->flush();

        return new JsonResponse(new WorkFolderContactResource($contact), StatusCode::CREATED);
    }
}
