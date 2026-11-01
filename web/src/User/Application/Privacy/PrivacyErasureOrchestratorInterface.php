<?php

declare(strict_types=1);

namespace User\Application\Privacy;

use User\Domain\Entities\UserEntity;

interface PrivacyErasureOrchestratorInterface
{
    public function preview(UserEntity $user): PrivacyErasurePreview;

    public function request(
        UserEntity $user,
        ?UserEntity $actor = null,
        string $actorType = 'user',
    ): PrivacyErasureReceipt;

    public function eraseImmediately(
        UserEntity $user,
        ?UserEntity $actor = null,
        string $actorType = 'user',
    ): PrivacyErasureReceipt;

    public function status(UserEntity $user): ?PrivacyErasureReceipt;

    public function process(string $requestId): PrivacyErasureReceipt;

    /** @return list<PrivacyErasureReceipt> */
    public function processPending(int $limit = 10): array;
}
