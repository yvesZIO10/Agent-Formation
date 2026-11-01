<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\Media\MediaApproval;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

/** A creation asked of a document's agent waits for the person above the threshold (e12). */
final class MediaApprovalTest extends TestCase
{
    public function testAPricyCreationForAPageWaitsForTheAgreementAndNothingElseDoes(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $approval = new MediaApproval($this->createMock(CostCalculator::class), 300);
        $chat = Fixtures::conversation($workspace, $user);
        $page = Fixtures::conversation($workspace, $user);
        $page->addMeta('editor_document_id', '01a0f6a5-8dc5-7294-a72e-925ee3b35dd3');

        $asked = $approval->ask($page, 924.0, ['prompt' => 'A bottle'], 'video');
        self::assertNotNull($asked);
        $payload = json_decode($asked->content, true);
        self::assertTrue($payload['needs_approval']);
        self::assertSame(924, (int) $payload['price_credits']);
        self::assertSame(0.0, (float) $asked->cost->value);

        self::assertNull($approval->ask($page, 924.0, ['confirmed' => true], 'video'));
        self::assertNull($approval->ask($page, 8.25, [], 'image'));
        self::assertNull($approval->ask($chat, 924.0, [], 'video'));
    }
}
