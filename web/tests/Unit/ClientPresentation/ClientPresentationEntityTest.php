<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class ClientPresentationEntityTest extends TestCase
{
    public function testPublishingKeepsExistingPublicTokenStable(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Website rebuild', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Client deck');

        $presentation->publish();
        $token = $presentation->getPublicToken();

        $presentation->publish();

        self::assertNotNull($token);
        self::assertSame($token, $presentation->getPublicToken());
    }
}
