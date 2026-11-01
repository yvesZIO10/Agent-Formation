<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\TranscriptionActionDocumentIdentity;
use Ai\Domain\Entities\TranscriptionEntity;
use Ai\Domain\ValueObjects\TranscriptionWorkspaceAction;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

/** A page written before the voices were named is not served again once they are (27/10). */
final class TranscriptionActionDocumentIdentityTest extends TestCase
{
    public function testRenamingAVoiceGivesANewPage(): void
    {
        $unnamed = $this->identity(null);

        self::assertSame(
            'editor:transcription:11111111-1111-4111-8111-111111111111:action:meeting_notes'
                . ':user:22222222-2222-4222-8222-222222222222',
            $unnamed,
        );
        self::assertSame($this->identity(['A' => 'Awa', 'B' => 'Daniel']), $this->identity(['B' => 'Daniel', 'A' => 'Awa']));
        self::assertNotSame($unnamed, $this->identity(['A' => 'Awa']));
        self::assertNotSame($this->identity(['A' => 'Awa']), $this->identity(['A' => 'Awa Diop']));
    }

    /** @param array<string,string>|null $names */
    private function identity(?array $names): string
    {
        $transcription = $this->createMock(TranscriptionEntity::class);
        $transcription->method('getId')->willReturn(new Id('11111111-1111-4111-8111-111111111111'));
        $transcription->method('getMeta')->with('speakers')->willReturn($names);
        $user = $this->createMock(UserEntity::class);
        $user->method('getId')->willReturn(new Id('22222222-2222-4222-8222-222222222222'));

        return (string) (new TranscriptionActionDocumentIdentity())
            ->forAction($transcription, TranscriptionWorkspaceAction::MEETING_NOTES, $user)
            ->value;
    }
}
