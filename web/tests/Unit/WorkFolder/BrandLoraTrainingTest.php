<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalClient;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use WorkFolder\Application\Services\BrandLoraTraining;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class BrandLoraTrainingTest extends TestCase
{
    public function testAFinishedTrainingIsReadyAndAFailedOneGivesTheCreditsBack(): void
    {
        $lora = fn (string $id) => ['id' => $id, 'name' => 'Flacon', 'trigger' => 'NKOA', 'status' => 'training', 'url' => '',
            'status_url' => "https://queue.fal.run/x/requests/$id/status", 'response_url' => "https://queue.fal.run/x/requests/$id", 'credits' => 7040.0, 'created_at' => 1];
        $ok = '01a0e954-9273-7361-8be4-d2da6d49be41';
        $ko = '01a0e954-9273-7361-8be4-d2da6d49be42';
        $kit = ['loras' => [$lora($ok), $lora($ko)]];

        $folder = $this->createMock(WorkFolderEntity::class);
        $folder->method('getBrandKit')->willReturnCallback(function () use (&$kit) { return $kit; });
        $folder->expects(self::once())->method('setBrandKit')->willReturnCallback(function (array $new) use (&$kit, &$folder) { $kit = $new; return $folder; });

        $fal = $this->createMock(FalClient::class);
        $fal->method('sendQueueRequest')->willReturnCallback(fn ($method, $url) => new Response(200, [], json_encode(['status' => str_contains($url, $ok) ? 'COMPLETED' : 'FAILED'])));
        $fal->method('readQueueResult')->willReturn((object) ['status' => 'OK', 'payload' => (object) ['diffusers_lora_file' => (object) ['url' => 'https://v3.fal.media/files/lora.safetensors']]]);

        // Only the failed training is refunded, once.
        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->expects(self::once())->method('addCredits')->with(self::callback(fn (CreditCount $count) => (float) $count->value === 7040.0));

        $training = new BrandLoraTraining($fal, $this->createMock(EntityManagerInterface::class), $this->createMock(FileService::class),
            $this->createMock(CostCalculator::class), $this->createMock(EventDispatcherInterface::class));

        self::assertTrue($training->refresh($workspace, $folder));
        self::assertSame(['ready', 'https://v3.fal.media/files/lora.safetensors'], [$kit['loras'][0]['status'], $kit['loras'][0]['url']]);
        self::assertSame('failed', $kit['loras'][1]['status']);
        // Nothing left to ask: a second look changes nothing and refunds nothing.
        self::assertFalse($training->refresh($workspace, $folder));
    }
}
