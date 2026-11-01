<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Access\Application\Services\WorkFolderClosureService;
use Tests\Support\Fixtures;
use WorkFolder\Application\Services\WorkFolderService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use WorkFolder\Infrastructure\Repositories\DoctrineOrm\WorkFolderRepository;

/** Searching a client's name also lists the folders under it, at any depth. */
final class WorkFolderSearchTest extends MySqlTestCase
{
    public function testAFolderIsFoundByTheNameOfAFolderAboveIt(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $em = $this->entityManager();
        $em->persist($user);
        $em->flush();

        $folders = new WorkFolderRepository($em);
        $service = new WorkFolderService($folders, new WorkFolderClosureService($em->getConnection()));
        $client = $service->create($workspace, WorkFolderType::CLIENT, 'Orange Côte d\'Ivoire', $user);
        $campaign = $service->create($workspace, WorkFolderType::PROJECT, 'Tabaski', $user, parent: $client);
        $shoot = $service->create($workspace, WorkFolderType::PROJECT, 'Tournage', $user, parent: $campaign);
        $other = $service->create($workspace, WorkFolderType::CLIENT, 'Autre client', $user);
        $em->clear();

        $names = static fn(iterable $found): array => array_map(
            static fn(WorkFolderEntity $folder): string => $folder->getName(),
            iterator_to_array($found, false),
        );

        $found = $names((new WorkFolderRepository($em))->filterByWorkspace($workspace)->search('Orange'));
        sort($found);
        self::assertSame(['Orange Côte d\'Ivoire', 'Tabaski', 'Tournage'], $found);

        // A name still matches on its own, with nothing pulled in from above.
        $alone = (new WorkFolderRepository($em))->filterByWorkspace($workspace)->search('Tournage');
        self::assertSame(['Tournage'], $names($alone));
        self::assertNotContains($other->getName(), $found);
    }
}
