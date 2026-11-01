<?php

declare(strict_types=1);

namespace User\Infrastructure\Services;

use Easy\Container\Attributes\Inject;
use Presentation\Resources\Api\UserResource;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use User\Domain\Entities\UserEntity;

class VerificationEmailService
{
    public function __construct(
        private EmailService $service,
        private CanonicalPublicUrl $publicUrls,
        // Not set yet: the mail still leaves, an invited person needs it to accept.
        #[Inject('option.site.email_verification_policy')]
        private ?string $policy = 'relaxed',
    ) {
    }

    public function send(UserEntity $user)
    {
        if (
            !in_array($this->policy, ['strict', 'relaxed'])
            || $user->isEmailVerified()->value
        ) {
            return;
        }

        // Create verification URL from the configured canonical origin.
        $path = '/verification/email'
            . '/' . (string) $user->getId()->getValue()
            . '/' . $user->getEmailVerificationToken()->value;

        $data = [
            'user' => new UserResource($user),
            'verification_url' => $this->publicUrls->forPath($path),
            'locale' => $user->getLanguage()->value,
        ];

        $this->service->sendTemplate(
            $user->requireContactEmail()->value,
            '@emails/verify-email.twig',
            $data
        );
    }
}
