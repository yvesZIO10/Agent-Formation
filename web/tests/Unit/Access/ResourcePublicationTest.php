<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use Access\Application\Services\ResourcePublisherRegistry;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\Publishing\ClientPresentationPublisher;
use Access\Infrastructure\Publishing\VisualStudioProjectPublisher;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

final class ResourcePublicationTest extends TestCase
{
    public function testAResourceWithNoPublicLinkSaysSoInsteadOfOfferingADeadSwitch(): void
    {
        $registry = $this->registry();

        // Most types have no link at all; the interface leaves the whole
        // section out on the strength of this answer.
        self::assertFalse($registry->supports(ResourceType::WORK_FOLDER));
        self::assertFalse($registry->supports(ResourceType::ASSISTANT));
        self::assertFalse($registry->current(ResourceType::WORK_FOLDER, new \stdClass())->enabled);

        self::assertTrue($registry->supports(ResourceType::CLIENT_PRESENTATION));
        self::assertTrue($registry->supports(ResourceType::VISUAL_STUDIO_PROJECT));
    }

    public function testRevokingAPresentationLinkDoesNotSendItBackToDraft(): void
    {
        $presentation = $this->presentation();
        $publisher = new ClientPresentationPublisher();

        $publisher->publish($presentation);
        $token = $presentation->getPublicToken();
        self::assertNotNull($token);

        $publisher->unpublish($presentation);

        // Disabled, not draft, and the token survives — revoking a link is not
        // the same act as unpublishing the work.
        self::assertFalse($presentation->isPubliclyReadable());
        self::assertSame(ClientPresentationEntity::STATUS_DISABLED, $presentation->getStatus());
        self::assertSame($token, $presentation->getPublicToken());
    }

    public function testAnExpiryAlreadySetSurvivesTurningTheLinkBackOn(): void
    {
        $presentation = $this->presentation();
        $publisher = new ClientPresentationPublisher();
        $deadline = new DateTimeImmutable('+30 days');

        $publisher->publish($presentation, $deadline);
        $publisher->unpublish($presentation);
        $publication = $publisher->publish($presentation);

        // The switch turns the link on and off; it does not own the deadline
        // the owner set in the presentation's own panel.
        self::assertSame($deadline->getTimestamp(), $publication->expiresAt?->getTimestamp());
    }

    public function testARevokedProjectLinkNeverComesBack(): void
    {
        $project = $this->project();
        $publisher = new VisualStudioProjectPublisher();

        $first = $publisher->publish($project);
        self::assertTrue($first->enabled);
        self::assertNotNull($first->path);

        $publisher->unpublish($project);
        self::assertFalse($publisher->current($project)->enabled);

        // Révoquer, c'est définitif : un lien déjà diffusé ne redevient jamais
        // valide, le prochain partage reçoit un nouveau jeton.
        self::assertNotSame($first->path, $publisher->publish($project)->path);
    }

    private function registry(): ResourcePublisherRegistry
    {
        return new ResourcePublisherRegistry(
            new ClientPresentationPublisher(),
            new VisualStudioProjectPublisher(),
        );
    }

    private function presentation(): ClientPresentationEntity
    {
        return (new \ReflectionClass(ClientPresentationEntity::class))->newInstanceWithoutConstructor();
    }

    private function project(): VisualStudioProjectEntity
    {
        $reflection = new \ReflectionClass(VisualStudioProjectEntity::class);
        $project = $reflection->newInstanceWithoutConstructor();
        // The share path embeds the project id, so it has to exist even when
        // the rest of the entity is irrelevant here.
        $id = $reflection->getProperty('id');
        $id->setAccessible(true);
        $id->setValue($project, new Id());

        return $project;
    }
}
