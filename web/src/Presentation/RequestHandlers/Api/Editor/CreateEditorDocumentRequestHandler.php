<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Repositories\LibraryItemRepositoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/', method: RequestMethod::POST)]
class CreateEditorDocumentRequestHandler extends EditorApi implements RequestHandlerInterface
{
    use FindsWorkFolder;
    use AuthorizesWorkFolderAccess;

    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private LibraryItemRepositoryInterface $documents,
        private EntityManagerInterface $em,
        ?EditorDocumentFormatter $formatter = null,
        private ?WorkFolderRepositoryInterface $folders = null,
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|nullable|string|max:255',
            'content' => 'sometimes|nullable|string',
            'editor_value' => 'sometimes|array',
            'model' => 'sometimes|nullable|string',
            'work_folder_id' => 'sometimes|nullable|uuid',
        ]);

        $payload = (object) $request->getParsedBody();

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $content = (string) ($payload->content ?? '');
        $editorValue = property_exists($payload, 'editor_value')
            ? $this->formatter->normalizeEditorValue($payload->editor_value)
            : $this->formatter->markdownToEditorValue($content);

        if (($editorValue['blocks'] ?? []) === [] && trim($content) !== '') {
            $editorValue = $this->formatter->markdownToEditorValue($content);
        }

        if ($content === '' && ($editorValue['blocks'] ?? []) !== []) {
            $content = $this->formatter->editorValueToMarkdown($editorValue);
        }

        $document = new DocumentEntity(
            $workspace,
            $user,
            new Model($payload->model ?? null),
            new Title($payload->title ?? null)
        );
        $document->setContent(new Content($content));
        $document->setEditorValue($editorValue);

        // A page created from its folder (e19) lives in it, and so inherits its
        // sharing: the account must be able to edit the folder, in this workspace.
        if (!empty($payload->work_folder_id) && $this->folders !== null) {
            $folder = $this->findWorkFolder(
                $request->withAttribute('work_folder_id', (string) $payload->work_folder_id),
                $this->folders,
                'work_folder_id',
                Permission::WORK_FOLDER_EDIT
            );
            if (!$folder->getWorkspace()->getId()->equals($workspace->getId())) {
                throw new NotFoundException(param: 'work_folder_id');
            }

            $document->setWorkFolder($folder)->addMeta('work_folder_name', $folder->getName());
            if ($folder->getParent()) {
                $document
                    ->addMeta('work_folder_parent_id', (string) $folder->getParent()->getId())
                    ->addMeta('work_folder_parent_name', $folder->getParent()->getName());
            }
        }

        $this->documents->add($document);
        $this->em->flush();

        return new JsonResponse(
            new EditorDocumentResource($document, $this->formatter),
            StatusCode::CREATED
        );
    }
}
