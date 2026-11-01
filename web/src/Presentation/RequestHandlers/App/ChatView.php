<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Infrastructure\Services\LegacyContentMigrator;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Assistant\Application\Commands\ReadAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Composio\Application\ComposioConnectionService;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\AssistantAccessControl;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Repositories\ConnectionRepositoryInterface;
use Presentation\Resources\Api\AssistantResource;
use Presentation\Resources\Api\ConversationResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Presentation\Services\BrainstormChatContext;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Presentation\Services\ChatModelDirectory;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/chat/[uuid:id]?', method: RequestMethod::GET)]
class ChatView extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private AssistantAccessControl $assistantAc,
        private Dispatcher $dispatcher,
        private LegacyContentMigrator $legacyContentMigrator,
        private LibraryItemAccessControl $ac,
        private ChatModelDirectory $models,
        private BrainstormChatContext $brainstorm,
        private ConnectionRepositoryInterface $connections,
        private ConnectorPolicy $connectorPolicy,
        #[Inject('option.features.chat.is_enabled')]
        private bool $isEnabled = false,
        private ?ComposioConnectionService $composio = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            return new RedirectResponse('/app');
        }

        $data = [];
        $data['services'] = $this->getServices($request);

        // Powers « Démarrer une discussion annexe » on a text selection: the
        // side thread is a second chat instance, hosted in the floating panel.
        $data += $this->brainstorm->forModule(
            'chat',
            __('Side chat'),
            $request->getAttribute(WorkspaceEntity::class)
        );

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $data['composio_invitation'] = $this->invitation($user);

        $data['connector_tools'] = $this->connectorTools(
            $request->getAttribute(WorkspaceEntity::class),
            $user
        );

        $data['connector_interfaces'] = $this->connectorPolicy->showsInterfaces();

        $resourceId = $request->getAttribute('id');

        if (!$resourceId) {
            return new ViewResponse(
                '/templates/app/chat.twig',
                $data
            );
        }

        $conversation = null;
        $assistant = null;

        // First check if the ID belongs to a document
        $cmd = new ReadLibraryItemCommand($resourceId);

        try {
            /** @var AbstractLibraryItemEntity */
            $conversation = $this->dispatcher->dispatch($cmd);

            $conversation = $this->populateConversationData(
                $conversation,
                $user,
                $data
            );
            if (!$conversation) {
                return new RedirectResponse('/app/chat');
            }
        } catch (LibraryItemNotFoundException $th) {
            // Do nothing
        }

        if (!$conversation) {
            $cmd = new ReadAssistantCommand($resourceId);

            try {
                /** @var AssistantEntity $assistant */
                $assistant = $this->dispatcher->dispatch($cmd);
                $data['assistant'] = new AssistantResource($assistant);

                if (
                    !$this->assistantAc->isGranted(
                        Permission::ASSISTANT_USE,
                        $user,
                        $assistant
                    )
                ) {
                    return new RedirectResponse('/app/chat');
                }
            } catch (AssistantNotFoundException $th) {
                // Neither conversation nor assistant found
                return new RedirectResponse('/app/chat');
            }
        }

        return new ViewResponse(
            '/templates/app/chat.twig',
            $data,
            headers: $conversation instanceof ConversationEntity && $conversation->isTemporary()
                ? ['Cache-Control' => 'no-store, private']
                : []
        );
    }

    /**
     * The tools this person could use and has not connected.
     *
     * Otherwise the assistant simply lacks them, and answers badly for a
     * reason nobody in the conversation can see. Shown on the empty screen
     * only — a chip before the first message, never an interruption during.
     *
     * @return array{items: list<array{slug:string,label:string,logo:null|string}>, more: bool}
     */
    private function invitation(UserEntity $user): array
    {
        $workspace = $user->getCurrentWorkspace();

        if (
            $this->composio === null
            || $workspace === null
            || !$this->composio->isGrantedFor($workspace)
        ) {
            return ['items' => [], 'more' => false];
        }

        // Four at most, the newest: with a thousand toolkits open, a list here
        // would bury the conversation it is meant to help start.
        return $this->composio->suggestions($user, $workspace, 4);
    }

    /**
     * @param array<string,mixed> $data
     */
    private function populateConversationData(
        AbstractLibraryItemEntity $item,
        UserEntity $user,
        array &$data,
    ): ?ConversationEntity {
        if (
            !$item instanceof ConversationEntity
            || !$this->ac->isGranted(
                Permission::LIBRARY_ITEM_READ,
                $user,
                $item
            )
        ) {
            return null;
        }

        $this->legacyContentMigrator->migrateConversation($item);
        $data['conversation'] = new ConversationResource(
            $item,
            ['messages']
        );

        $last = $item->getLastMessage();
        if (!$last) {
            return $item;
        }

        $assistant = $last->getAssistant();
        if (
            $assistant
            && $this->assistantAc->isGranted(
                Permission::ASSISTANT_USE,
                $user,
                $assistant
            )
        ) {
            $data['assistant'] = new AssistantResource($assistant);
        }
        $data['model'] = $last->getModel()->value;

        return $item;
    }

    /** @return list<array<string,mixed>> */
    private function getServices(ServerRequestInterface $request): array
    {
        return $this->models->services($request->getAttribute(WorkspaceEntity::class));
    }

    /**
     * Names for the member's connector tools, keyed by tool key, so the
     * chat can say "Linear · Search issues" rather than show a generated
     * key. The keys of every connection are included, not only usable
     * ones: past conversations still show calls made through them.
     *
     * @return array<string,array{name:string,connector:string,icon:?string}>
     */
    private function connectorTools(WorkspaceEntity $ws, UserEntity $user): array
    {
        $tools = [];

        /** @var ConnectionEntity $connection */
        foreach ($this->connections->filterByWorkspace($ws)->filterByUser($user) as $connection) {
            $connector = $connection->getConnector();

            foreach ($connection->getTools() as $tool) {
                $tools[$tool->getToolKey()->value] = [
                    'name' => $tool->getLabel(),
                    'connector' => (string) $connector->getName()->value,
                    'icon' => $connector->getIconUrl()->value,
                ];
            }
        }

        return $tools;
    }
}
