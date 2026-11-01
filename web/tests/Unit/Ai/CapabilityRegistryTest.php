<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Tools\CapabilityRegistry;
use Ai\Infrastructure\Services\Tools\ChatHistory;
use Ai\Infrastructure\Services\Tools\ForgetMemory;
use Ai\Infrastructure\Services\Tools\GenerateDocument;
use Ai\Infrastructure\Services\Tools\GeneratePdf;
use Ai\Infrastructure\Services\Tools\GetMemory;
use Ai\Infrastructure\Services\Tools\GoogleSearch;
use Ai\Infrastructure\Services\Tools\SaveMemory;
use Ai\Infrastructure\Services\Tools\WebExtract;
use Ai\Infrastructure\Services\Tools\WebRead;
use Ai\Infrastructure\Services\Tools\WebSearch;
use Billing\Domain\ValueObjects\PlanConfig;
use PHPUnit\Framework\TestCase;

final class CapabilityRegistryTest extends TestCase
{
    public function testNormalizesCapabilitiesAndMapsMemoryTools(): void
    {
        $registry = new CapabilityRegistry();

        self::assertNull($registry->normalize(null));
        self::assertNull($registry->toolKeysFor(null));

        self::assertSame(
            ['memory', 'web_search'],
            $registry->normalize(['memory', 'memory', 'unknown', '', 'web_search'])
        );

        // Se souvenir de faits et relire des conversations sont deux capacites
        // distinctes, vendables separement.
        self::assertSame(
            [
                GetMemory::LOOKUP_KEY,
                SaveMemory::LOOKUP_KEY,
                ForgetMemory::LOOKUP_KEY,
            ],
            $registry->toolKeysFor(['memory'])
        );

        self::assertSame(
            [ChatHistory::LOOKUP_KEY],
            $registry->toolKeysFor(['chat_history'])
        );

        self::assertSame(
            ['search_workspace_knowledge'],
            $registry->toolKeysFor(['workspace_knowledge'])
        );
    }

    public function testAvailabilityCombinesPlanAndGlobalFeatureFlags(): void
    {
        $registry = new CapabilityRegistry();
        $plan = new PlanConfig([
            'chat' => ['is_enabled' => true],
            'tools' => [
                GoogleSearch::LOOKUP_KEY => true,
                WebSearch::LOOKUP_KEY => true,
                WebRead::LOOKUP_KEY => true,
                WebExtract::LOOKUP_KEY => true,
                'memory' => false,
            ],
        ]);

        $capabilities = $this->indexByKey($registry->allForPlan($plan, [
            GoogleSearch::LOOKUP_KEY => ['is_enabled' => false],
            WebSearch::LOOKUP_KEY => ['is_enabled' => true],
            WebRead::LOOKUP_KEY => ['is_enabled' => true],
            WebExtract::LOOKUP_KEY => ['is_enabled' => true],
            'memory' => ['is_enabled' => true],
        ]));

        self::assertTrue($capabilities['web_search']['is_available']);
        self::assertContains(WebSearch::LOOKUP_KEY, $capabilities['web_search']['tool_keys']);
        self::assertTrue($capabilities['web_read']['is_available']);
        self::assertContains(WebRead::LOOKUP_KEY, $capabilities['web_read']['tool_keys']);
        self::assertTrue($capabilities['web_extract']['is_available']);
        self::assertContains(WebExtract::LOOKUP_KEY, $capabilities['web_extract']['tool_keys']);

        self::assertTrue($capabilities['google_search']['is_plan_allowed']);
        self::assertFalse($capabilities['google_search']['is_feature_enabled']);
        self::assertFalse($capabilities['google_search']['is_available']);
        self::assertSame(
            'feature_disabled',
            $capabilities['google_search']['unavailable_reason']
        );

        self::assertFalse($capabilities['memory']['is_plan_allowed']);
        self::assertTrue($capabilities['memory']['is_feature_enabled']);
        self::assertFalse($capabilities['memory']['is_available']);
        self::assertSame(
            'plan_not_allowed',
            $capabilities['memory']['unavailable_reason']
        );

        self::assertTrue($capabilities['generate_document']['is_available']);
        self::assertContains(
            GenerateDocument::LOOKUP_KEY,
            $capabilities['generate_document']['tool_keys']
        );
        self::assertTrue($capabilities['generate_pdf']['is_available']);
        self::assertContains(
            GeneratePdf::LOOKUP_KEY,
            $capabilities['generate_pdf']['tool_keys']
        );
    }

    public function testPlanCanExplicitlyDisablePdfGeneration(): void
    {
        $registry = new CapabilityRegistry();
        $plan = new PlanConfig([
            'chat' => ['is_enabled' => true],
            'tools' => [
                GeneratePdf::LOOKUP_KEY => false,
            ],
        ]);

        $capabilities = $this->indexByKey($registry->allForPlan($plan));

        self::assertFalse($plan->tools[GeneratePdf::LOOKUP_KEY]);
        self::assertFalse($capabilities['generate_pdf']['is_available']);
        self::assertSame(
            'plan_not_allowed',
            $capabilities['generate_pdf']['unavailable_reason']
        );
    }

    /**
     * @param array<int,array<string,mixed>> $capabilities
     * @return array<string,array<string,mixed>>
     */
    private function indexByKey(array $capabilities): array
    {
        $indexed = [];
        foreach ($capabilities as $capability) {
            $indexed[$capability['key']] = $capability;
        }

        return $indexed;
    }
}
