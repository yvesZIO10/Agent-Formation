<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\EditorDocumentFormatter;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\EditorDocumentResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use WorkFolder\Domain\Repositories\WorkFolderTaskRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/editor/[uuid:id]?', method: RequestMethod::GET)]
class EditorView extends AppView implements RequestHandlerInterface
{
    private const CHAT_MODEL_CATEGORIES = [
        'instant' => [
            'label' => 'Instant',
            'description' => 'Fast for simple questions.',
        ],
        'standard' => [
            'label' => 'Standard',
            'description' => 'Balanced, recommended for everyday use.',
        ],
        'pro' => [
            'label' => 'Pro',
            'description' => 'Best quality for documents and analysis.',
        ],
        'expert' => [
            'label' => 'Expert',
            'description' => 'Strong reasoning for complex requests.',
        ],
    ];

    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $accessControl,
        private ModelRegistry $registry,
        private EditorDocumentFormatter $formatter,
        private WorkFolderTaskRepositoryInterface $tasks,
        #[Inject('option.features.writer.is_enabled')]
        private bool $isEnabled = true,
        #[Inject('option.features.chat.model_categories')]
        private mixed $modelCategories = [],
        private ?\Ai\Infrastructure\Services\AudioPreparation $preparation = null,
        private ?\Ai\Infrastructure\Services\CostCalculator $costs = null,
        private ?\Presentation\Services\DocumentTemplates $templates = null,
        private ?\Access\Domain\Services\AccessDecisionService $access = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            return new RedirectResponse('/app');
        }

        $data = [
            'services' => $this->getServices($request),
            // The templates of a blank page (e15): the platform's and the admin's.
            'document_templates' => ($this->templates ?? new \Presentation\Services\DocumentTemplates())->all(),
            // « / Record a meeting » (e09): the Meetings capture, with its size limit and its price per minute.
            'meeting_capture' => [
                'max_bytes' => $this->preparation?->available() === true
                    ? \Shared\Infrastructure\Uploads\UploadPolicy::MEETING_MAX_BYTES
                    : \Shared\Infrastructure\Uploads\UploadPolicy::AUDIO_MAX_BYTES,
                'credits_per_minute' => $this->costs !== null
                    ? (float) $this->costs->calculate(60, new \Ai\Domain\ValueObjects\Model(\Ai\Infrastructure\Services\OpenAi\TranscriptionService::DIARIZE))->value
                    : null,
            ],
        ];

        $id = $request->getAttribute('id');
        if (!$id) {
            return new ViewResponse('/templates/app/editor.twig', $data);
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));
        } catch (LibraryItemNotFoundException) {
            // A dead link says so (r08): /app/editor would create a new, empty document.
            return new ViewResponse('/templates/app/editor-missing.twig');
        }

        if (
            !$item instanceof DocumentEntity
            || ($user->getRole() !== Role::ADMIN
                && !$item->getWorkspace()->getId()->equals($workspace->getId()))
            || !$this->accessControl->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item)
        ) {
            return new ViewResponse('/templates/app/editor-missing.twig');
        }

        $workFolderMeta = $this->workFolderMeta($item);
        $taskTitleFallback = $this->taskTitleFallback($item, $workspace);

        if ($workFolderMeta !== null) {
            if ($taskTitleFallback !== null) {
                $workFolderMeta['task_title'] = $taskTitleFallback;
            }

            $data['active_menu'] = '/app/work-folders';
            $data['editor_work_folder_href'] = $workFolderMeta['href'];
        }

        $extra = [
            'work_folder' => $workFolderMeta,
        ];

        if ($taskTitleFallback !== null && trim((string) ($item->getTitle()->value ?? '')) === '') {
            $extra['title'] = $taskTitleFallback;
        }

        $data['document'] = new EditorDocumentResource($item, $this->formatter, $extra);
        // Who may resolve a thread, as the comment handlers decide it (r10).
        $data['can_moderate_comments'] = \Access\Domain\ValueObjects\AccessPolicyMode::current() !== \Access\Domain\ValueObjects\AccessPolicyMode::ENFORCE
            || ($this->access?->decide($user, $item)->role?->includes(\Access\Domain\ValueObjects\AccessRole::MANAGER) ?? false);
        $data['model'] = $item->getModel()->value;
        // Opened in the chat's Canvas (02/10): the page alone, without the app around it.
        $data['embedded'] = ($request->getQueryParams()['embed'] ?? null) === 'canvas';

        return new ViewResponse('/templates/app/editor.twig', $data);
    }

    /**
     * @return null|array<string,string>
     */
    private function workFolderMeta(DocumentEntity $document): ?array
    {
        $folderId = $document->getMeta('work_folder_id');
        if (!is_string($folderId) || trim($folderId) === '') {
            return null;
        }

        $meta = [
            'id' => $folderId,
            'href' => '/app/work-folders/' . $folderId,
        ];

        $folderName = $document->getMeta('work_folder_name');
        if (is_string($folderName) && trim($folderName) !== '') {
            $meta['name'] = trim($folderName);
        }

        $taskId = $document->getMeta('work_folder_task_id');
        if (is_string($taskId) && trim($taskId) !== '') {
            $meta['task_id'] = trim($taskId);
        }

        $sourceTaskId = $document->getMeta('work_folder_source_task_id');
        if (is_string($sourceTaskId) && trim($sourceTaskId) !== '') {
            $meta['source_task_id'] = trim($sourceTaskId);
        }

        $parentId = $document->getMeta('work_folder_parent_id');
        if (is_string($parentId) && trim($parentId) !== '') {
            $meta['parent_id'] = trim($parentId);
            $meta['parent_href'] = '/app/work-folders/' . trim($parentId);
        }

        $parentName = $document->getMeta('work_folder_parent_name');
        if (is_string($parentName) && trim($parentName) !== '') {
            $meta['parent_name'] = trim($parentName);
        }

        return $meta;
    }

    private function taskTitleFallback(DocumentEntity $document, WorkspaceEntity $workspace): ?string
    {
        $taskId = $document->getMeta('work_folder_task_id');
        if (!is_string($taskId) || trim($taskId) === '') {
            return null;
        }

        try {
            $task = $this->tasks->ofId(new Id(trim($taskId)));
        } catch (Throwable) {
            return null;
        }

        if (!$task->getFolder()->getWorkspace()->getId()->equals($workspace->getId())) {
            return null;
        }

        if (!$task->getDocument()->getId()->equals($document->getId())) {
            return null;
        }

        $title = trim($task->getTitle());

        return $title === '' ? null : $title;
    }

    private function getServices(ServerRequestInterface $request): array
    {
        $granted = [];
        $categories = $this->normalizeModelCategories($this->modelCategories);

        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $subscription = $workspace->getSubscription();

        if ($subscription) {
            $granted = $subscription->getPlan()->getConfig()->models;
        }

        $services = [];
        foreach ($this->registry['directory'] as $service) {
            $models = array_filter(
                $service['models'],
                fn($model) => $model['type'] === 'llm'
                    && ($model['enabled'] ?? false)
            );

            array_walk(
                $models,
                function (&$model) use ($granted, $categories) {
                    unset($model['rates']);
                    $model['granted'] = $granted === null
                        || ($granted[$model['key']] ?? false);
                    $category = $this->modelCategory((string) ($model['key'] ?? ''), $categories);
                    $model['chat_category'] = $category;
                    $model['chat_category_label'] = self::CHAT_MODEL_CATEGORIES[$category]['label'];
                    $model['chat_category_description'] = __(self::CHAT_MODEL_CATEGORIES[$category]['description']);
                }
            );

            $models = array_values($models);
            if ($models === []) {
                continue;
            }

            $service['models'] = $models;
            $accepted = ['key', 'name', 'icon', 'models'];
            $services[] = array_intersect_key($service, array_flip($accepted));
        }

        return $services;
    }

    /**
     * @return array<string,string>
     */
    private function normalizeModelCategories(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            $value = (array) $value;
        }

        if (!is_array($value)) {
            return [];
        }

        $normalized = [];
        foreach ($value as $model => $category) {
            if (!is_scalar($model) || !is_scalar($category)) {
                continue;
            }

            $category = (string) $category;
            if (!array_key_exists($category, self::CHAT_MODEL_CATEGORIES)) {
                continue;
            }

            $normalized[(string) $model] = $category;
        }

        return $normalized;
    }

    /**
     * @param array<string,string> $categories
     */
    private function modelCategory(string $modelKey, array $categories): string
    {
        return $categories[$modelKey] ?? 'standard';
    }
}
