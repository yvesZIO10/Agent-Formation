<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Resources\Api\ClientPresentationRecipientResource;
use Presentation\Resources\Api\ClientPresentationResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/presentations/[uuid:id]', method: RequestMethod::GET)]
class ClientPresentationView extends AppView implements RequestHandlerInterface
{
    public function __construct(
        private ClientPresentationRepositoryInterface $presentations,
        private ClientPresentationCommentRepositoryInterface $comments,
        private ClientPresentationRecipientRepositoryInterface $recipients,
        private AccessDecisionService $access,
        private ClientPresentationPublicAccess $publicAccess,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);

        try {
            $presentation = $this->presentations->ofId(new Id((string) $request->getAttribute('id')));
        } catch (ClientPresentationNotFoundException) {
            return new RedirectResponse('/app/work-folders');
        }

        $legacyGranted = $presentation->getWorkspace()->getId()->equals($workspace->getId())
            && $presentation->getUser()->getId()->equals($user->getId());
        $this->access->compareLegacyDecision(
            $legacyGranted,
            AccessCapability::READ,
            $user,
            $presentation,
        );
        $granted = AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
            ? $this->access->isGranted(AccessCapability::READ, $user, $presentation)
            : $legacyGranted;
        if (!$granted) {
            return new RedirectResponse('/app/work-folders');
        }

        $commentResources = [];
        foreach ($this->comments->filterByPresentation($presentation) as $comment) {
            $commentResources[] = (new ClientPresentationCommentResource($comment))->jsonSerialize();
        }

        // "See it as the client will": the client's page, with what is
        // written now. Nothing is published, sent or counted as a visit.
        if (($request->getQueryParams()['preview'] ?? null) !== null) {
            return new ViewResponse('/templates/client-presentation-public.twig', [
                'presentation' => $this->previewResource($presentation, $commentResources),
                'recipient' => null,
                'preview' => ['back_url' => '/app/presentations/' . (string) $presentation->getId()],
            ]);
        }

        $recipientResources = [];
        foreach ($this->recipients->filterByPresentation($presentation) as $recipient) {
            $recipientResources[] = (new ClientPresentationRecipientResource($recipient))->jsonSerialize();
        }

        return new ViewResponse('/templates/app/client-presentation.twig', [
            'presentation' => new ClientPresentationResource($presentation, $commentResources, $recipientResources),
            'active_menu' => '/app/work-folders',
        ]);
    }

    private function previewResource(ClientPresentationEntity $presentation, array $comments): array
    {
        $resource = $this->publicAccess->resource($presentation, $comments);

        // Before publishing there are no signed public links: the author's
        // session loads the media the way the editor does.
        $stored = array_values(array_filter($presentation->getContent()['blocks'] ?? [], 'is_array'));
        foreach ($resource['content']['blocks'] ?? [] as $index => $block) {
            if (($block['type'] ?? null) !== 'avataworkAsset') {
                continue;
            }

            foreach (['preview_url', 'thumbnail_url'] as $key) {
                if (empty($block['data'][$key])) {
                    $resource['content']['blocks'][$index]['data'][$key] = $stored[$index]['data'][$key] ?? null;
                }
            }
        }

        return $resource;
    }
}
