<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Entities\EditorDocumentRevisionEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]/revisions/[uuid:revisionId]/restore', method: RequestMethod::POST)]
final class RestoreEditorRevisionRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private EntityManagerInterface $em,
        private EditorDocumentRevisionService $revisionService,
        ?EditorDocumentFormatter $formatter = null,
        private ?\Presentation\Services\EditorAssetAccess $assets = null,
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_EDIT
        );

        $revision = $this->em->getRepository(EditorDocumentRevisionEntity::class)
            ->find(new Id((string) $request->getAttribute('revisionId')));

        if (!$revision instanceof EditorDocumentRevisionEntity) {
            throw new NotFoundException(param: 'revisionId');
        }

        if (!$revision->getDocument()->getId()->equals($document->getId())) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        $editorValue = $this->formatter->normalizeEditorValue($revision->getEditorValue());
        $content = $revision->getContent() !== ''
            ? $revision->getContent()
            : $this->formatter->editorValueToMarkdown($editorValue);

        // A media this person cannot read stays as it is now, as in any of their saves (e20).
        if ($this->assets !== null) {
            [$editorValue, $kept] = $this->assets->keepHidden($editorValue, $document->getEditorValue(), $user, $document);
            if ($kept) {
                $content = $this->formatter->editorValueToMarkdown($editorValue);
            }
        }

        $before = $document->getEditorValue()['blocks'] ?? [];
        $document->setTitle(new Title($revision->getTitle()));
        $document->setContent(new Content($content));
        $document->setEditorValue($editorValue);

        (new \Ai\Application\Services\EditorBlockAuthors($this->formatter))->record($document, $before, $user);
        $this->revisionService->record($document, $user, 'restore');
        $this->em->flush();

        return new JsonResponse(new EditorDocumentResource($document, $this->formatter));
    }
}
