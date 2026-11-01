<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\CommandHandlers\UpdateLibraryItemCommandHandler;
use Ai\Application\Commands\UpdateLibraryItemCommand;
use Ai\Domain\Entities\MemoryEntity;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\State;
use Ai\Domain\ValueObjects\Visibility;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\MemoryResource;
use Tests\Support\Fixtures;
use Tests\Support\InMemoryLibraryItemRepository;

final class MemoryContractTest extends TestCase
{
    /**
     * Le constructeur reaffectait cost et visibility apres le parent, avec des
     * arguments nullables, sur des proprietes non nullables. Construire sans
     * 4e ni 5e argument levait donc une TypeError.
     */
    public function testConstructionWithoutCostOrVisibilityKeepsParentDefaults(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $memory = new MemoryEntity($workspace, $user, new Content('J\'habite a Lyon.'));

        self::assertSame(Visibility::PRIVATE, $memory->getVisibility());
        self::assertSame(0.0, (float) $memory->getCost()->value);
        self::assertSame(State::COMPLETED, $memory->getState());
        self::assertSame('J\'habite a Lyon.', $memory->getContent()->value);
    }

    public function testExplicitCostAndVisibilityStillWin(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $memory = new MemoryEntity(
            $workspace,
            $user,
            new Content('Je travaille dans le conseil.'),
            new \Billing\Domain\ValueObjects\CreditCount(4),
            Visibility::WORKSPACE,
        );

        self::assertSame(Visibility::WORKSPACE, $memory->getVisibility());
        self::assertSame(4.0, (float) $memory->getCost()->value);
    }

    /**
     * L'API validait et acceptait `content` sur un souvenir, mais le handler
     * reservait la branche aux documents : le PATCH renvoyait 200 en jetant la
     * modification.
     */
    public function testUpdateHandlerActuallyEditsMemoryContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $memory = new MemoryEntity($workspace, $user, new Content('J\'habite a Lyon.'));

        $command = new UpdateLibraryItemCommand($memory);
        $command->setContent('J\'habite a Paris.');

        (new UpdateLibraryItemCommandHandler(new InMemoryLibraryItemRepository()))
            ->handle($command);

        self::assertSame('J\'habite a Paris.', $memory->getContent()->value);
    }

    public function testResourceExposesTitleAndPinnedState(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $memory = new MemoryEntity($workspace, $user, new Content('Je bois du the.'));

        $payload = (new MemoryResource($memory))->jsonSerialize();

        self::assertSame('memory', $payload['object']);
        self::assertArrayHasKey('title', $payload);
        self::assertFalse($payload['is_pinned']);

        $memory->pin();
        self::assertTrue((new MemoryResource($memory))->jsonSerialize()['is_pinned']);
    }

    /**
     * search() ne regarde que le titre, qu'un souvenir n'a jamais : le champ de
     * recherche de l'ecran des souvenirs ne trouvait rien.
     */
    public function testSearchMemoryContentMatchesOnTheContent(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $repo = new InMemoryLibraryItemRepository();
        $repo->add(new MemoryEntity($workspace, $user, new Content('J\'habite a Lyon.')));
        $repo->add(new MemoryEntity($workspace, $user, new Content('Je bois du the.')));

        $found = iterator_to_array($repo->searchMemoryContent('Lyon'));

        self::assertCount(1, $found);
        self::assertSame('J\'habite a Lyon.', reset($found)->getContent()->value);
    }
}
