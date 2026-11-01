<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Editor;

use Ai\Application\Services\EditorBlockAuthors;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Application\Services\EditorDocumentMergeService;
use Ai\Application\Services\EditorDocumentRevisionService;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Title;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Middlewares\DemoEnvironmentMiddleware;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Services\EditorAssetAccess;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderTaskEntity;

#[Middleware(DemoEnvironmentMiddleware::class)]
#[Route(path: '/[uuid:id]', method: RequestMethod::PATCH)]
class UpdateEditorDocumentRequestHandler extends EditorApi implements RequestHandlerInterface
{
    private EditorDocumentFormatter $formatter;

    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private Dispatcher $dispatcher,
        private Validator $validator,
        private EntityManagerInterface $em,
        private EditorDocumentMergeService $mergeService,
        private EditorDocumentRevisionService $revisionService,
        ?EditorDocumentFormatter $formatter = null,
        private ?\AgentWork\Application\DeliverableEdits $deliverableEdits = null,
        private EditorBlockAuthors $authors = new EditorBlockAuthors(),
        private ?EditorAssetAccess $assets = null,
    ) {
        $this->formatter = $formatter ?? new EditorDocumentFormatter();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'title' => 'sometimes|nullable|string|max:255',
            'content' => 'sometimes|nullable|string',
            'editor_value' => 'sometimes|array',
            'base_editor_value' => 'sometimes|array',
            'editor_version' => 'sometimes|integer',
            'tab_id' => 'sometimes|nullable|string|max:80',
        ]);

        $document = $this->document(
            $request,
            $this->dispatcher,
            $this->accessControl,
            Permission::LIBRARY_ITEM_EDIT
        );
        $payload = (object) $request->getParsedBody();
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        // The blocks before this write, to know which ones it changed.
        $before = $document->getEditorValue()['blocks'] ?? [];

        $hasEditorValue = property_exists($payload, 'editor_value');
        $hasContent = property_exists($payload, 'content');
        // A JSON body is decoded into objects (RequestBodyParserMiddleware):
        // with `is_array` alone, no save from a page ever reached the merge.
        $hasBaseEditorValue = property_exists($payload, 'base_editor_value')
            && (is_array($payload->base_editor_value) || is_object($payload->base_editor_value));

        if (
            property_exists($payload, 'editor_version')
            && (int) $payload->editor_version < $document->getEditorVersion()
        ) {
            if ($hasEditorValue && $hasBaseEditorValue) {
                $merge = $this->mergeService->merge(
                    $this->formatter->normalizeEditorValue($payload->base_editor_value),
                    $this->formatter->normalizeEditorValue($payload->editor_value),
                    $this->formatter->ensureEditorValue(
                        $document->getEditorValue(),
                        $document->getContent()->value ?? ''
                    )
                );

                if (($merge['status'] ?? null) === 'merged') {
                    if (property_exists($payload, 'title')) {
                        $document->setTitle(new Title($payload->title ?: null));
                        $this->syncTaskTitle($document, $payload);
                    }

                    $editorValue = $this->keepHidden(
                        $this->formatter->normalizeEditorValue($merge['merged']),
                        $document,
                        $user
                    )[0];
                    $document->setContent(new Content(
                        $this->formatter->editorValueToMarkdown($editorValue)
                    ));
                    $document->setEditorValue($editorValue);
                    $this->authors->record($document, $before, $user);
                    $this->revisionService->record($document, $user, 'merge');
                    $this->em->flush();
                    $this->deliverableEdits?->record($document);

                    return new JsonResponse(new EditorDocumentResource(
                        $document,
                        $this->formatter,
                        [
                            'collaboration' => [
                                'status' => 'merged',
                                'message' => __('Remote changes were merged with your edits.'),
                            ],
                        ]
                    ));
                }

                return new JsonResponse([
                    'message' => __('This document has conflicting block edits. Choose how to resolve them.'),
                    'document' => new EditorDocumentResource($document, $this->formatter),
                    'conflicts' => $merge['conflicts'] ?? [],
                ], StatusCode::CONFLICT);
            }

            return new JsonResponse([
                'message' => __('This document changed in another tab. Review the latest version before saving again.'),
                'document' => new EditorDocumentResource($document, $this->formatter),
            ], StatusCode::CONFLICT);
        }

        if (property_exists($payload, 'title')) {
            $document->setTitle(new Title($payload->title ?: null));
            $this->syncTaskTitle($document, $payload);
        }

        if ($hasEditorValue) {
            [$editorValue, $keptHidden] = $this->keepHidden(
                $this->formatter->normalizeEditorValue($payload->editor_value),
                $document,
                $user
            );
            // The page sent its Markdown without the media it may not show.
            $content = $hasContent && !$keptHidden
                ? (string) ($payload->content ?? '')
                : $this->formatter->editorValueToMarkdown($editorValue);

            if (($editorValue['blocks'] ?? []) === [] && trim($content) !== '') {
                $editorValue = $this->formatter->markdownToEditorValue($content);
            }

            $document->setContent(new Content($content));
            $document->setEditorValue(
                $editorValue,
                property_exists($payload, 'editor_version')
                    ? (int) $payload->editor_version
                    : null
            );
        } elseif ($hasContent) {
            $content = (string) ($payload->content ?? '');
            $document->setContent(new Content($content));

            if ($document->getEditorValue() === null) {
                $document->setEditorValue($this->formatter->markdownToEditorValue($content));
            }
        }

        if ($hasEditorValue || $hasContent) {
            $this->authors->record($document, $before, $user);
        }
        $this->revisionService->record($document, $user);
        $this->em->flush();
        // An Agent's deliverable edited in the editor (measure, 26/09).
        if ($hasContent || $hasEditorValue) { $this->deliverableEdits?->record($document); }

        return new JsonResponse(
            new EditorDocumentResource($document, $this->formatter)
        );
    }

    /**
     * The Library media this person cannot read stay as stored, and none is put
     * in (EditorAssetAccess): their page only showed them as held back.
     *
     * @return array{0: array, 1: bool}
     */
    private function keepHidden(array $editorValue, DocumentEntity $document, UserEntity $user): array
    {
        return $this->assets?->keepHidden($editorValue, $document->getEditorValue(), $user, $document)
            ?? [$editorValue, false];
    }

    private function syncTaskTitle(object $document, object $payload): void
    {
        if (!property_exists($payload, 'title')) {
            return;
        }

        $title = trim((string) ($payload->title ?? ''));
        if ($title === '') {
            return;
        }

        $taskId = $document->getMeta('work_folder_task_id');
        if (!is_string($taskId) || trim($taskId) === '') {
            return;
        }

        try {
            $task = $this->em->find(WorkFolderTaskEntity::class, new Id(trim($taskId)));
        } catch (Throwable) {
            return;
        }

        if (!$task instanceof WorkFolderTaskEntity) {
            return;
        }

        if (!$task->getFolder()->getWorkspace()->getId()->equals($document->getWorkspace()->getId())) {
            return;
        }

        $task->setTitle($title);
    }
}
