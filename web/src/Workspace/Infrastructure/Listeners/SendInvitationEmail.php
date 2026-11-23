<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Listeners;

use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Email\EmailService;
use Throwable;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Events\InvitationCreatedEvent;

class SendInvitationEmail
{
    public function __construct(
        private EmailService $service,
        private Dispatcher $dispatcher,
        private CanonicalPublicUrl $publicUrls,
    ) {
    }

    public function __invoke(InvitationCreatedEvent $event)
    {

        $inv = $event->invitation;
        $ws = $inv->getWorkspace();

        // Create accept invitation URL from the configured canonical origin.
        $path = '/invitations/' . $inv->getToken();

        $data = [
            'email' => $inv->getEmail()->value,
            'workspace' => new WorkspaceResource($ws),
            'accept_invitation_url' => $this->publicUrls->forPath($path),
            'invited_by' => $event->invitedBy,
            'learner' => !$inv->getRole()->takesCreatorSeat(),
        ];

        $user = $this->getUser($inv->getEmail()->value);
        if ($user) {
            $data['locale'] = $user->getLanguage()->value;
        }

        // A link nobody received is a failed invitation, not a silent one.
        $this->service->sendTemplateOrFail(
            $inv->getEmail()->value,
            '@emails/workspace-invitation.twig',
            $data
        );
    }

    private function getUser(string $email): ?UserEntity
    {
        try {
            $cmd = new ReadUserCommand($email);
            return $this->dispatcher->dispatch($cmd);
        } catch (Throwable $th) {
            //throw $th;
        }

        return null;
    }
}
