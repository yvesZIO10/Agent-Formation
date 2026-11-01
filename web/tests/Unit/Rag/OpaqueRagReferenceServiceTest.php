<?php

declare(strict_types=1);

namespace Tests\Unit\Rag;

use PHPUnit\Framework\TestCase;
use Rag\Application\Services\OpaqueRagReferenceService;

final class OpaqueRagReferenceServiceTest extends TestCase
{
    private string|false $previousProcessValue;
    private bool $hadEnvironmentValue;
    private mixed $previousEnvironmentValue;

    protected function setUp(): void
    {
        $this->previousProcessValue = getenv('PINECONE_GLOBAL_ENABLED');
        $this->hadEnvironmentValue = array_key_exists('PINECONE_GLOBAL_ENABLED', $_ENV);
        $this->previousEnvironmentValue = $_ENV['PINECONE_GLOBAL_ENABLED'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->previousProcessValue === false) {
            putenv('PINECONE_GLOBAL_ENABLED');
        } else {
            putenv('PINECONE_GLOBAL_ENABLED=' . $this->previousProcessValue);
        }

        if ($this->hadEnvironmentValue) {
            $_ENV['PINECONE_GLOBAL_ENABLED'] = $this->previousEnvironmentValue;
        } else {
            unset($_ENV['PINECONE_GLOBAL_ENABLED']);
        }
    }

    public function testEnvironmentFlagLoadedByDotenvIsUsedWhenProcessVariableIsAbsent(): void
    {
        putenv('PINECONE_GLOBAL_ENABLED');
        $_ENV['PINECONE_GLOBAL_ENABLED'] = 'true';

        self::assertTrue((new OpaqueRagReferenceService())->environmentEnabled());
    }

    public function testExplicitProcessVariableKeepsPriorityOverDotenvValue(): void
    {
        putenv('PINECONE_GLOBAL_ENABLED=false');
        $_ENV['PINECONE_GLOBAL_ENABLED'] = 'true';

        self::assertFalse((new OpaqueRagReferenceService())->environmentEnabled());
    }

    public function testConfiguredReferenceKeyTakesPriorityOverEnvironmentFallback(): void
    {
        putenv('PINECONE_REFERENCE_KEY=environment-reference-key-with-32-characters');
        $service = new OpaqueRagReferenceService(
            configuredReferenceKey: 'configured-reference-key-with-32-characters',
        );

        self::assertTrue($service->hasReferenceKey());
        self::assertSame(
            substr(hash_hmac('sha256', "test\0value", 'configured-reference-key-with-32-characters'), 0, 40),
            $service->reference('test', 'value'),
        );
    }
}
