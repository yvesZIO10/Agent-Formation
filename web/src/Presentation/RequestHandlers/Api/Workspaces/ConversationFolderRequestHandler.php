<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Renames a folder, or deletes it: its threads stay, out of any folder. */
#[Route(path: '/[uuid:id]/conversation-folders/[uuid:fid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/conversation-folders/[uuid:fid]', method: RequestMethod::DELETE)]
class ConversationFolderRequestHandler extends ConversationApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $workspace = $this->workspace($this->ac, $request);
        $folder = $this->folder($this->em, $request, $workspace, (string) $request->getAttribute('fid'), 'fid');

        if ($request->getMethod() === RequestMethod::DELETE->value) {
            $this->em->remove($folder);

            return new EmptyResponse();
        }

        $this->validator->validateRequest($request, [
            'name' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:500',
            'instructions' => 'nullable|string|max:8000',
            'pinned' => 'nullable|boolean',
            'kb_item_ids' => 'nullable|array',
        ]);
        $body = (array) ($request->getParsedBody() ?? []);
        if (array_key_exists('name', $body) && is_string($body['name']) && trim($body['name']) !== '') {
            $folder->rename($body['name']);
        }
        if (array_key_exists('description', $body)) {
            $folder->describe(is_string($body['description']) ? $body['description'] : null);
        }
        if (array_key_exists('instructions', $body)) {
            $folder->instruct(is_string($body['instructions']) ? $body['instructions'] : null);
        }
        if (array_key_exists('pinned', $body)) {
            $folder->pin((bool) $body['pinned']);
        }
        if (array_key_exists('kb_item_ids', $body) && is_array($body['kb_item_ids'])) {
            $folder->setKbItemIds(array_values(array_filter($body['kb_item_ids'], 'is_string')));
        }

        return new JsonResponse(ConversationResource::folder($folder));
    }
}
