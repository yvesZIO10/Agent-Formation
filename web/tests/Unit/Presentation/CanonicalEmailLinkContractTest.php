<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class CanonicalEmailLinkContractTest extends TestCase
{
    public function testPresentationEmailLinksNeverUseRequestAuthority(): void
    {
        $root = dirname(__DIR__, 3);
        $files = [
            'src/Presentation/RequestHandlers/Api/PublicClientPresentationReviewRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/PublicClientPresentationCommentRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/ClientPresentations/'
                . 'RequestClientPresentationReviewRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/ClientPresentations/SendClientPresentationRequestHandler.php',
            'src/User/Infrastructure/Listeners/SendPasswordRecoveryEmail.php',
            'src/User/Infrastructure/Services/VerificationEmailService.php',
            'src/Workspace/Infrastructure/Listeners/SendInvitationEmail.php',
        ];

        foreach ($files as $file) {
            $source = file_get_contents($root . '/' . $file);
            self::assertIsString($source);
            self::assertStringNotContainsString('getAuthority()', $source);
            self::assertStringContainsString('CanonicalPublicUrl', $source);
        }
    }
}
