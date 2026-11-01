<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\CountLibraryItemsCommand;
use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Ai\Infrastructure\Services\Luma\QueueItemSynchronizer as LumaQueueItemSynchronizer;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Infrastructure\OptionResolver;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\PresetResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Services\BrainstormChatContext;
use Presentation\Response\RedirectResponse;
use Preset\Application\Commands\CountPresetsCommand;
use Preset\Application\Commands\ListPresetsCommand;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/video/[uuid:id]?', method: RequestMethod::GET)]
class VideoView extends AppView implements
    RequestHandlerInterface
{
    private const PRESET_TYPE = Type::VIDEO_GENERATION;

    private const ITEM_TYPE = ItemType::VIDEO;

    /** How many templates the shelf above the composer shows. */
    private const SHELF_SIZE = 5;

    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $ac,
        private ModelRegistry $registry,
        private OptionResolver $resolver,
        private CostCalculator $calc,
        private QueueItemSynchronizer $falAiSyncer,
        private LumaQueueItemSynchronizer $lumaSyncer,
        private BrainstormChatContext $brainstorm,
        #[Inject('option.features.video.is_enabled')]
        private bool $isEnabled = false,

        #[Inject('option.features.community.is_enabled')]
        private bool $communityEnabled = false,

        #[Inject('option.features.community.min_items')]
        private int $communityMinItems = 10,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            return new RedirectResponse('/app');
        }

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $id = $request->getAttribute('id');
        $data = [];

        if ($id) {
            $cmd = new ReadLibraryItemCommand($id);

            try {
                $video = $this->dispatcher->dispatch($cmd);

                if (
                    !($video instanceof VideoEntity)
                    || !$this->ac->isGranted(Permission::LIBRARY_ITEM_READ, $user, $video)
                ) {
                    return new RedirectResponse('/app/video');
                }

                $video = $this->falAiSyncer->sync($video);
                $video = $this->lumaSyncer->sync($video);
            } catch (LibraryItemNotFoundException $th) {
                return new RedirectResponse('/app/video');
            }

            $data['video'] = new VideoResource($video);
        }

        $data['services'] = $this->getServices($request);
        $data['templates'] = $this->getTemplates(
            $request->getAttribute(WorkspaceEntity::class)
        );
        $data['template_count'] = $this->countTemplates();
        $data['community_available'] = $this->isCommunityAvailable();
        // Avatawork: the feature itself, apart from its display threshold, so
        // a link to the tab (/app/explore) can still open it empty.
        $data['community_enabled'] = $this->communityEnabled;

        $data += $this->brainstorm->forModule(
            'video',
            __('Video brainstorm'),
            $request->getAttribute(WorkspaceEntity::class)
        );

        return new ViewResponse(
            '/templates/app/video.twig',
            $data
        );
    }

    private function getServices(ServerRequestInterface $request): array
    {
        return (new \Presentation\Services\StudioModels($this->registry, $this->resolver, $this->calc))
            ->services($request->getAttribute(WorkspaceEntity::class), 'video');
    }

    /**
     * Templates for the tool's shelf and tab.
     *
     * Every active template is listed, including ones the workspace's plan
     * withholds -- those render as upgrade tiles, the same bargain the Writer
     * preset grid already makes. The server re-checks on submit, so nothing
     * rests on the client honouring it.
     */
    private function getTemplates(WorkspaceEntity $ws): array
    {
        $cmd = new ListPresetsCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->type = self::PRESET_TYPE;
        $cmd->setLimit(self::SHELF_SIZE);

        $templates = [];
        foreach ($this->dispatcher->dispatch($cmd) as $preset) {
            $templates[] = new PresetResource($preset, $ws);
        }

        return $templates;
    }

    private function countTemplates(): int
    {
        $cmd = new CountPresetsCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->type = self::PRESET_TYPE;

        return (int) $this->dispatcher->dispatch($cmd);
    }

    /**
     * Whether the Community tab has enough behind it to be worth showing.
     *
     * The threshold exists so nobody's first sight of the feature is an empty
     * grid: below it the tab stays hidden, and the tool looks exactly as it
     * did before sharing was switched on.
     */
    private function isCommunityAvailable(): bool
    {
        if (!$this->communityEnabled) {
            return false;
        }

        if ($this->communityMinItems < 1) {
            return true;
        }

        $cmd = new CountLibraryItemsCommand();
        $cmd->community = true;
        $cmd->type = self::ITEM_TYPE;
        $cmd->setState(State::COMPLETED, State::UNREAD);

        return (int) $this->dispatcher->dispatch($cmd) >= $this->communityMinItems;
    }
}
