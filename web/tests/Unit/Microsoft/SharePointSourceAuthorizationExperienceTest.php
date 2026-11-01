<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use PHPUnit\Framework\TestCase;

final class SharePointSourceAuthorizationExperienceTest extends TestCase
{
    public function test_unverified_site_authorization_is_a_controlled_business_error(): void
    {
        $handler = file_get_contents(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/Microsoft/ConnectSharePointSiteRequestHandler.php');
        $template = file_get_contents(dirname(__DIR__, 3) . '/resources/assets/js/app/sharepoint-sources.js');

        self::assertIsString($handler);
        self::assertIsString($template);
        self::assertStringContainsString('SHAREPOINT_SITE_AUTHORIZATION_REQUIRED', $handler);
        self::assertStringContainsString('StatusCode::UNPROCESSABLE_ENTITY', $handler);
        self::assertStringContainsString("payload.code === 'SHAREPOINT_SITE_AUTHORIZATION_REQUIRED'", $template);
        // What is missing and who to ask, not a dead end.
        self::assertStringContainsString('missing: Array.isArray(payload.missing)', $template);
        self::assertStringContainsString('SHAREPOINT_SITE_NOT_FOUND', $template);
        self::assertStringContainsString("'web_url' => \$site->getWebUrl()", file_get_contents(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/Microsoft/ReadMicrosoftWorkspaceRequestHandler.php'));
        // A site already open is carried on with rather than refused.
        self::assertStringContainsString('next = this.sites.find(', $template);
        self::assertStringContainsString('normalizedSiteUrl', $template);
        self::assertStringContainsString('existingBinding', $template);
        self::assertStringContainsString('binding.root_item_id === scope.id', $template);
        self::assertStringContainsString("\$existing->getDisplayPath() === '/'", file_get_contents(dirname(__DIR__, 3) . '/src/Microsoft/Application/SharePoint/SharePointConnectionService.php'));
        self::assertStringContainsString('WORK_FOLDER_ALREADY_BOUND_TO_SHAREPOINT', file_get_contents(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/Microsoft/CreateSharePointBindingRequestHandler.php'));
        self::assertStringContainsString('$existing !== null', file_get_contents(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/SharePointSources/CreateSharePointSourceRequestHandler.php'));
        self::assertStringContainsString('/sources/sharepoint/options', $template);
        self::assertStringNotContainsString('this.connections = (await response.json()).connections', $template);
        $options = file_get_contents(dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/SharePointSources/ReadSharePointSourceOptionsRequestHandler.php');
        self::assertIsString($options);
        self::assertStringContainsString('Permission::WORKSPACE_OWNER', $options);
        self::assertStringNotContainsString('tenant_ref', $options);
        self::assertStringNotContainsString('selected_grants', $options);
        self::assertStringNotContainsString('Vérifiez son adresse et vos droits.', $template);
    }
}
