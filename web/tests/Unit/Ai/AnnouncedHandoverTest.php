<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\AnnouncedHandover;
use PHPUnit\Framework\TestCase;

final class AnnouncedHandoverTest extends TestCase
{
    private const AGENTS = [['id' => 'studio', 'name' => 'Studio vidéo'], ['id' => 'rapports', 'name' => 'Rapports'], ['id' => 'short', 'name' => 'Studio']];

    public function testTheLaunchTheChatAnnouncedIsTheOneItMeant(): void
    {
        // t26, 02/10: the sentence written without any call.
        self::assertSame('studio', AnnouncedHandover::agentFor('Je confie la réalisation de ce film court au Studio vidéo, il s\'en occupe dès maintenant. — L’équipe Dunia.', self::AGENTS));
        self::assertSame('rapports', AnnouncedHandover::agentFor('Je transmets ta note à Rapports, tu l\'auras dans quelques minutes.', self::AGENTS));
        self::assertSame('rapports', AnnouncedHandover::agentFor('I’m handing this to Rapports now.', self::AGENTS));
    }

    public function testNothingIsLaunchedForAnOfferAWorkAlreadyRunningOrTheChatsOwnWork(): void
    {
        self::assertNull(AnnouncedHandover::agentFor('Voulez-vous que je confie ce film au Studio vidéo ?', self::AGENTS));
        self::assertNull(AnnouncedHandover::agentFor('Le Studio vidéo s\'en occupe toujours : il en est au montage.', self::AGENTS));
        self::assertNull(AnnouncedHandover::agentFor('Je lance une recherche sur le web pour te répondre.', self::AGENTS));
        self::assertNull(AnnouncedHandover::agentFor('C’est fait : Studio vidéo a terminé.', self::AGENTS));
    }
}
