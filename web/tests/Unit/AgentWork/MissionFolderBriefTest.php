<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class MissionFolderBriefTest extends TestCase
{
    public function testAnAgentIsToldTheFolderNameTypeAndSummaryNotOnlyItsId(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Boulangerie Diallo', $owner);
        $folder->setSummary(str_repeat('Trois boutiques à Dakar. ', 100));
        $brief = (new ReflectionMethod(MissionService::class, 'folderBrief'))->invoke(null, $folder);

        self::assertStringContainsString('« Boulangerie Diallo » (client, id ' . $folder->getId(), $brief);
        self::assertStringContainsString('Résumé : Trois boutiques à Dakar.', $brief);
        self::assertStringContainsString("n'est pas un répertoire", $brief);
        self::assertStringNotContainsString('Site web', $brief);
        self::assertLessThan(1800, mb_strlen($brief));
    }

    /** 27/10: an Agent whose sheet closes the folders is told nothing of the folder. */
    public function testAnAgentClosedToFoldersIsToldNothingOfTheFolder(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Boulangerie Diallo', $owner);
        $folder->setSummary('Trois boutiques à Dakar.');
        $brief = new ReflectionMethod(MissionService::class, 'briefFor');

        self::assertSame('', $brief->invoke(null, $folder, ['folders' => 'none']));
        self::assertStringContainsString('Boulangerie Diallo', $brief->invoke(null, $folder, ['folders' => 'read']));
        self::assertStringContainsString('Boulangerie Diallo', $brief->invoke(null, $folder, null));
    }
}
