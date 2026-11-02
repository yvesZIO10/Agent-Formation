<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;

final class OptionSecretRenderingContractTest extends TestCase
{
    public function testIntercomTemplateOnlyConsumesServerDerivedHash(): void
    {
        $template = $this->readProjectFile(
            'resources/views/snippets/script-tags/head.twig'
        );

        self::assertStringContainsString('intercom_user_hash', $template);
        self::assertStringNotContainsString(
            'option.script_tags.intercom.secret_key',
            $template
        );
        self::assertStringNotContainsString('hash_hmac(', $template);
    }

    public function testSpecializedOptionRoutesUseTheSharedSecretPreserver(): void
    {
        $handlers = [
            'SaveSmtpOptionsRequestHandler.php',
        ];

        foreach ($handlers as $handler) {
            $source = $this->readProjectFile(
                'src/Presentation/RequestHandlers/Admin/Api/Options/' . $handler
            );
            self::assertStringContainsString(
                '$this->secretPreserver->preserve(',
                $source,
                $handler
            );
        }
    }

    private function readProjectFile(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents);

        return $contents;
    }
}
