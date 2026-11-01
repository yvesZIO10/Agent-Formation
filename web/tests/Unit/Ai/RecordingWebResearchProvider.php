<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\WebResearch\WebResearchProviderInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchResponse;

final class RecordingWebResearchProvider implements WebResearchProviderInterface
{
    /** @var array<string,mixed> */
    public array $lastSearchPayload = [];

    /** @var list<array<string,mixed>> */
    public array $searchPayloads = [];

    /** @var array<string,mixed> */
    public array $lastScrapePayload = [];

    /** @var list<array<string,mixed>> */
    public array $scrapePayloads = [];

    /** @var array<string,mixed> */
    public array $lastMapPayload = [];

    /** @var list<array<string,mixed>> */
    public array $mapPayloads = [];

    /** @var array<string,mixed> */
    public array $lastCrawlPayload = [];

    public int $crawlStatusCalls = 0;
    public int $crawlCalls = 0;

    public function __construct(
        private WebResearchResponse|array|null $searchResponse = null,
        private WebResearchResponse|array|null $scrapeResponse = null,
        // Accepts a list so a preview combining several filters — one lookup
        // per term — can hand back a different result for each.
        private WebResearchResponse|array|null $mapResponse = null,
        private ?WebResearchResponse $crawlResponse = null,
        /** @var array<string,int> */
        private array $maximumCredits = [],
    ) {}

    public function isConfigured(): bool
    {
        return true;
    }

    public function estimateMaximumCredits(string $operation, array $payload = []): int
    {
        if (array_key_exists($operation, $this->maximumCredits)) {
            return $this->maximumCredits[$operation];
        }

        return match ($operation) {
            'map', 'scrape' => 1,
            'crawl' => max(1, min(100, (int) ($payload['limit'] ?? 1))),
            'crawl_status' => 0,
            default => 1,
        };
    }

    public function search(array $payload): WebResearchResponse
    {
        $this->lastSearchPayload = $payload;
        $this->searchPayloads[] = $payload;

        if (is_array($this->searchResponse)) {
            $response = array_shift($this->searchResponse);

            return $response instanceof WebResearchResponse
                ? $response
                : new WebResearchResponse(['success' => true, 'data' => ['web' => []]]);
        }

        return $this->searchResponse ?? new WebResearchResponse(['success' => true, 'data' => ['web' => []]]);
    }

    public function scrape(array $payload): WebResearchResponse
    {
        $this->lastScrapePayload = $payload;
        $this->scrapePayloads[] = $payload;

        if (is_array($this->scrapeResponse)) {
            $response = array_shift($this->scrapeResponse);
            if ($response instanceof \Throwable) {
                throw $response;
            }

            return $response instanceof WebResearchResponse
                ? $response
                : new WebResearchResponse(['success' => true, 'data' => ['summary' => '']]);
        }

        return $this->scrapeResponse ?? new WebResearchResponse(['success' => true, 'data' => ['summary' => '']]);
    }

    public function map(array $payload): WebResearchResponse
    {
        $this->lastMapPayload = $payload;
        $this->mapPayloads[] = $payload;

        if (is_array($this->mapResponse)) {
            $response = array_shift($this->mapResponse);
            if ($response instanceof \Throwable) {
                throw $response;
            }

            return $response instanceof WebResearchResponse
                ? $response
                : new WebResearchResponse(['success' => true, 'links' => []]);
        }

        return $this->mapResponse ?? new WebResearchResponse(['success' => true, 'links' => []]);
    }

    public function crawl(array $payload): WebResearchResponse
    {
        $this->crawlCalls++;
        $this->lastCrawlPayload = $payload;

        return $this->crawlResponse ?? new WebResearchResponse(['success' => true, 'id' => 'crawl-job']);
    }

    public function crawlStatus(string $jobId): WebResearchResponse
    {
        $this->crawlStatusCalls++;

        return $this->crawlResponse ?? new WebResearchResponse(['success' => true, 'id' => $jobId, 'status' => 'completed']);
    }
}
