<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\WebMonitorEntity;
use Ai\Domain\Repositories\WebMonitorRepositoryInterface;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Tools\WebMonitor;
use Ai\Infrastructure\Services\WebResearch\WebResearchResultNormalizer;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Iterator;
use PHPUnit\Framework\TestCase;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Tests\Support\Fixtures;
use WorkFolder\Domain\Entities\WorkFolderEntity;

require_once __DIR__ . '/RecordingWebResearchProvider.php';

final class WebMonitorTest extends TestCase
{
    public function testCreatesLocalMonitorRecord(): void
    {
        $repo = new class implements WebMonitorRepositoryInterface {
            public ?WebMonitorEntity $monitor = null;
            public bool $flushed = false;

            public function add(WebMonitorEntity $monitor): static { $this->monitor = $monitor; return $this; }
            public function remove(WebMonitorEntity $monitor): static { return $this; }
            public function ofId(Id $id): WebMonitorEntity { return $this->monitor; }
            public function dueActive(int $limit = 20): Iterator { return new \ArrayIterator([]); }
            public function filterByFolder(WorkFolderEntity $folder): static { return $this; }
            public function getIterator(): Iterator { return new \ArrayIterator([]); }
            public function slice(int $start, int $size = 20): static { return $this; }
            public function count(): int { return $this->monitor ? 1 : 0; }
            public function flush(): void { $this->flushed = true; }
            public function setMaxResults(MaxResults $maxResults): static { return $this; }
        };

        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $tool = new WebMonitor(
            new RecordingWebResearchProvider(),
            new WebResearchResultNormalizer(),
            new WebResearchUrlGuard(),
            $this->createMock(CostCalculator::class),
            $repo,
            true
        );

        $response = $tool->call($conversation, $workspace, $user, params: [
            'action' => 'create',
            'url' => 'https://example.com/watch',
            'frequency_minutes' => 60,
        ]);

        self::assertTrue($repo->flushed);
        self::assertInstanceOf(WebMonitorEntity::class, $repo->monitor);
        self::assertSame('https://example.com/watch', $repo->monitor->getUrl());
        self::assertSame(60, $repo->monitor->getFrequencyMinutes());
        self::assertStringContainsString('"action": "created"', $response->content);
    }
}
