<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Resources\Api\TranscriptionResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/transcriber/[uuid:id]?', method: RequestMethod::GET)]
class TranscriberView extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private LibraryItemAccessControl $ac,

        #[Inject('option.features.transcriber.is_enabled')]
        private bool $isEnabled = false,
        private ?\Ai\Infrastructure\Services\AudioPreparation $preparation = null,
        private ?\Ai\Infrastructure\Services\CostCalculator $costs = null,
        private ?\Presentation\Services\ChatModelDirectory $models = null,
        private ?\Presentation\Services\BrainstormChatContext $chat = null,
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
        // Above the provider's 25 MB only when the server can prepare the audio (ffmpeg, t05).
        $data = ['max_bytes' => $this->preparation?->available() === true
            ? \Shared\Infrastructure\Uploads\UploadPolicy::MEETING_MAX_BYTES
            : \Shared\Infrastructure\Uploads\UploadPolicy::AUDIO_MAX_BYTES,
            // The price of a minute, so the page shows the cost before sending (t05); the title adds a little.
            'credits_per_minute' => $this->costs !== null
                ? (float) $this->costs->calculate(60, new \Ai\Domain\ValueObjects\Model(\Ai\Infrastructure\Services\OpenAi\TranscriptionService::DIARIZE))->value
                : null];

        $data['people'] = $this->people($request, $user);
        // The chat of the meeting's panel (01/11), the document's own.
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $data['chat_services'] = $this->models?->services($workspace) ?? [];
        $data['chat_file_types'] = $this->chat?->fileTypes($workspace) ?? [];

        if ($id) {
            $cmd = new ReadLibraryItemCommand($id);

            try {
                $transcription = $this->dispatcher->dispatch($cmd);

                if (
                    !($transcription instanceof TranscriptionEntity)
                    || !$this->ac->isGranted(Permission::LIBRARY_ITEM_READ, $user, $transcription)
                ) {
                    return new RedirectResponse('/app/transcriber');
                }
            } catch (LibraryItemNotFoundException $th) {
                return new RedirectResponse('/app/transcriber');
            }

            $data['transcription'] = new TranscriptionResource($transcription);
        }

        return new ViewResponse(
            '/templates/app/transcriber.twig',
            $data
        );
    }

    /**
     * The members of the space a voice can be (29/10): naming one links the
     * voice to them, so a task can later be given to that person.
     *
     * @return list<array{id:string,name:string,me:bool}>
     */
    private function people(ServerRequestInterface $request, UserEntity $user): array
    {
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $members = $workspace instanceof WorkspaceEntity
            ? [$workspace->getOwner(), ...$workspace->getUsers()]
            : [$user];
        $people = [];
        foreach ($members as $member) {
            $name = trim($member->getFirstName()->value . ' ' . $member->getLastName()->value);
            $people[(string) $member->getId()] = [
                'id' => (string) $member->getId(),
                'name' => $name !== '' ? $name : (string) $member->getEmail()?->value,
                'me' => $member->getId()->equals($user->getId()),
            ];
        }

        return array_values($people);
    }
}
