<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Temporal;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Watch\Domain\Services\EvidenceStorageInterface;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineArtifactStore;
use Watch\Infrastructure\Temporal\Execute\WatchPipelineStage;

final class WatchPipelineArtifactStoreTest extends TestCase
{
    public function testManifestRoundTripIsPrivateAndDeterministic(): void
    {
        $evidence = new MemoryEvidenceStorage();
        $store = new WatchPipelineArtifactStore($evidence);
        $key = $store->put('019f-run-1', WatchPipelineStage::ANALYZE, [
            'signals' => [['semantic_key' => str_repeat('a', 64)]],
            '_usage' => ['ai_requests' => 1],
        ]);

        self::assertSame('_pipeline/019f-run-1/analysis.json', $key);
        self::assertTrue($store->exists('019f-run-1', WatchPipelineStage::ANALYZE));
        self::assertSame(1, $store->get('019f-run-1', WatchPipelineStage::ANALYZE)['_usage']['ai_requests']);
        self::assertStringNotContainsString('raw content', implode('', array_values($evidence->files)));

        $store->deleteRun('019f-run-1');
        self::assertFalse($store->exists('019f-run-1', WatchPipelineStage::ANALYZE));
    }

    public function testManifestKeyCannotEscapeStoragePrefix(): void
    {
        $this->expectException(\RuntimeException::class);
        (new WatchPipelineArtifactStore(new MemoryEvidenceStorage()))->key('../tenant', WatchPipelineStage::PLAN);
    }
}

final class MemoryEvidenceStorage implements EvidenceStorageInterface
{
    /** @var array<string,string> */
    public array $files = [];

    public function put(string $key, string $contents, array $metadata = []): void
    {
        $this->files[$key] = $contents;
    }
    public function read(string $key): string
    {
        return $this->files[$key] ?? throw new InvalidArgumentException('Missing evidence.');
    }
    public function delete(string $key): void
    {
        unset($this->files[$key]);
    }
    public function deletePrefix(string $prefix): void
    {
        foreach (array_keys($this->files) as $key) {
            if ($key === $prefix || str_starts_with($key, $prefix . '/')) {
                unset($this->files[$key]);
            }
        }
    }
    public function exists(string $key): bool
    {
        return isset($this->files[$key]);
    }
}
