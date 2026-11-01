<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class RagWorkspaceReadAuthorizationTest extends TestCase
{
    /** @dataProvider managementEndpointProvider */
    public function testRagConsoleEndpointsRequireWorkspaceManagement(string $path): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/' . $path);

        self::assertIsString($source);
        self::assertStringContainsString('Permission::WORKSPACE_OWNER', $source);
    }

    public static function managementEndpointProvider(): array
    {
        return [
            'control plane' => ['src/Presentation/RequestHandlers/Api/Rag/ReadRagWorkspaceRequestHandler.php'],
            'test search' => ['src/Presentation/RequestHandlers/Api/Rag/SearchRagWorkspaceRequestHandler.php'],
        ];
    }

    public function testChatAvailabilityEndpointNeedsOnlyWorkspaceRead(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/Rag/ReadWorkspaceKnowledgeCapabilityRequestHandler.php');

        self::assertIsString($source);
        self::assertStringContainsString('Permission::WORKSPACE_READ', $source);
    }
}
