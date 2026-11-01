<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\ConversationEntity;
use Ai\Domain\Entities\DocumentEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Dataset\Application\Services\AccessibleDataUnitResolver;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\AccessControls\ToolAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Resources\Api\PresetResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Presentation\Services\ChatModelDirectory;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\Placeholder\ParserService;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The preset wizard: the preset's questions, one screen at a time, ending in a
 * chat.
 *
 * The route still accepts a library item's id, but only to forward it. Writer
 * documents became conversations, and the URLs that pointed at them are in
 * people's bookmarks and shared links. Avatawork documents live on in the
 * Editor, so their old Writer links go there.
 */
#[Route(path: '/writer/[uuid:id]?', method: RequestMethod::GET)]
class WriterView  extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ParserService $parser,
        private LibraryItemAccessControl $ac,
        private PresetAccessControl $presetAccess,
        private AccessibleDataUnitResolver $sourceResolver,
        private ChatModelDirectory $models,
        private ToolAccessControl $tools,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        // The Writer needs Chat: the wizard's output is a conversation, and
        // without Chat the user would be sent to a page that turns them away.
        if (!$this->tools->isWriterGranted($ws)) {
            return new RedirectResponse('/app');
        }

        $id = $request->getAttribute('id');

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        // Nothing to ask about without a preset — free-form writing is a chat.
        if (!$id) {
            return new RedirectResponse('/app/presets');
        }

        // An id that names a library item is an old link. Send it where its
        // content now lives rather than 404ing a URL somebody saved.
        try {
            $item = $this->dispatcher->dispatch(new ReadLibraryItemCommand($id));

            if ($this->ac->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item)) {
                if ($item instanceof ConversationEntity) {
                    return new RedirectResponse('/app/chat/' . $item->getId());
                }

                if ($item instanceof DocumentEntity) {
                    return new RedirectResponse('/app/editor/' . $item->getId());
                }
            }

            return new RedirectResponse('/app/presets');
        } catch (LibraryItemNotFoundException $th) {
            // Not a library item at all. Fall through to the preset wizard.
        }

        try {
            /** @var PresetEntity $preset */
            $preset = $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            return new RedirectResponse('/app/presets');
        }

        if (
            $preset->getType() !== Type::COMPLETION
            || $preset->getStatus() !== Status::ACTIVE
            || !$this->presetAccess->isGranted(Permission::PRESET_USE, $user, $preset)
            || trim($preset->getTitle()->value) === ''
            || trim((string) $preset->getTemplate()->value) === ''
        ) {
            return new RedirectResponse('/app/presets');
        }

        $data = [
            'preset' => new PresetResource($preset),
            'placeholders' => $this->parser->parse($preset->getTemplate()->value),
            'services' => $this->models->services($ws),
            'can_edit_preset' => $this->presetAccess->isGranted(
                Permission::PRESET_EDIT,
                $user,
                $preset
            ),
        ];

        // The knowledge source this person last used with this preset.
        $source = $this->sourceResolver->resolve(
            $user->getPreferences()->getTemplateSourceDefault(
                (string) $ws->getId()->getValue(),
                (string) $preset->getId()->getValue(),
            ),
            $ws,
            $user
        );

        if ($source instanceof FileUnitEntity) {
            $data['selected_source'] = new FileUnitResource($source, ['user']);
        } elseif ($source instanceof LinkUnitEntity) {
            $data['selected_source'] = new LinkUnitResource($source, ['user']);
        }

        return new ViewResponse('/templates/app/preset-wizard.twig', $data);
    }
}
