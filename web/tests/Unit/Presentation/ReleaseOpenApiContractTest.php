<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class ReleaseOpenApiContractTest extends TestCase
{
    /** @var array<string,mixed> */
    private array $document;

    protected function setUp(): void
    {
        $contents = (string) file_get_contents(
            dirname(__DIR__, 3) . '/docs/openapi.json',
        );
        $this->document = json_decode(
            $contents,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
    }

    public function testWatchMonthlyQuotaResponseIsDocumented(): void
    {
        $response = $this->document['paths']['/watches/{watch_id}/run']
            ['post']['responses']['429'];
        self::assertSame(
            '#/components/schemas/WatchQuotaError',
            $response['content']['application/json']['schema']['$ref'],
        );

        $schema = $this->document['components']['schemas']['WatchQuotaError'];
        self::assertSame(
            'monthly_provider_credit_cap',
            $schema['properties']['code']['const'],
        );
        foreach (['required', 'remaining', 'resets_at'] as $field) {
            self::assertContains($field, $schema['required']);
        }
    }

    public function testWebImportCreditBlockingAndItemCodesAreDocumented(): void
    {
        $crawl = $this->document['paths']
            ['/work-folders/{folder_id}/web-import/crawl']['post'];
        self::assertSame(
            '#/components/schemas/WebImportResult',
            $crawl['responses']['200']['content']['application/json']
                ['schema']['properties']['results']['items']['$ref'],
        );
        self::assertArrayHasKey(
            'error_code',
            $this->document['components']['schemas']['WebImportResult']['properties'],
        );
        self::assertContains(
            'blocked_credits',
            $this->document['components']['schemas']['WebIngestionJob']
                ['properties']['status']['enum'],
        );
    }

    public function testBrainstormListReferencesTheImplementedHandler(): void
    {
        self::assertSame(
            'Presentation\\RequestHandlers\\Api\\Ai\\ListBrainstormsRequestHandler',
            $this->document['paths']['/ai/[services]?/conversations/brainstorm']
                ['get']['x-avatawork-handler'],
        );
    }
}
