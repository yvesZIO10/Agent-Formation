<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use PHPUnit\Framework\TestCase;

final class ClientPresentationEncodingTest extends TestCase
{
    public function testUserFacingPresentationFilesDoNotContainMojibakeMarkers(): void
    {
        $root = dirname(__DIR__, 3);
        $files = [
            'resources/assets/js/app/client-presentation.js',
            'resources/assets/js/client-presentation-public.js',
            'resources/views/templates/app/client-presentation.twig',
            'resources/views/templates/client-presentation-public.twig',
            'resources/emails/client-presentation-feedback.twig',
            'resources/emails/client-presentation-review-owner.twig',
            'resources/emails/client-presentation-review-receipt.twig',
            'resources/emails/client-presentation-review-request.twig',
            'resources/emails/client-presentation-share.twig',
            'src/ClientPresentation/Application/Services/ClientPresentationRenderer.php',
            'src/ClientPresentation/Application/Services/ClientPresentationTemplateCatalog.php',
            'src/ClientPresentation/Application/Services/ClientPresentationReviewAudit.php',
            'src/ClientPresentation/Domain/Entities/ClientPresentationEntity.php',
            'src/Presentation/RequestHandlers/Api/ClientPresentations/ApplyClientPresentationTemplateRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/ClientPresentations/ExportClientPresentationRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/ClientPresentations/RequestClientPresentationReviewRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/PublicClientPresentationCommentRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/PublicClientPresentationReviewRequestHandler.php',
            'src/Presentation/RequestHandlers/Api/PublicClientPresentationUnlockRequestHandler.php',
            'src/Presentation/RequestHandlers/ClientPresentationPublicAssetRequestHandler.php',
            'src/Presentation/RequestHandlers/ClientPresentationPublicView.php',
        ];
        $markers = array_map(
            static fn (string $sequence): string => json_decode('"' . $sequence . '"', false, 512, JSON_THROW_ON_ERROR),
            [
                '\u00c3',
                '\u00c2',
                '\u00e2\u20ac\u2122',
                '\u00e2\u20ac\u0153',
                '\u00e2\u20ac\u02dc',
                '\u00e2\u20ac\ufffd',
                '\u00e2\u20ac\u201c',
                '\u00e2\u20ac\u201d',
                '\u00e2\u20ac\u00a6',
                '\ufffd',
            ]
        );

        foreach ($files as $file) {
            $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $file);
            self::assertFileExists($path);
            $content = file_get_contents($path);
            self::assertIsString($content);

            foreach ($markers as $marker) {
                self::assertStringNotContainsString($marker, $content, $file . ' contains mojibake marker ' . $marker);
            }
        }
    }
}
