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

    public function testPaymentFormsNeverFlattenOrSerializeSecretsIntoAlpineState(): void
    {
        $stripe = $this->readProjectFile(
            'src/Billing/Infrastructure/Payments/Gateways/Stripe/settings.twig'
        );
        $paypal = $this->readProjectFile(
            'src/Billing/Infrastructure/Payments/Gateways/PayPal/settings.twig'
        );

        foreach (
            [
                'name="stripe[secret_key]"',
                'name="stripe[webhook_secret]"',
                'test_secret_key:',
                'live_secret_key:',
                'test_webhook_secret:',
                'live_webhook_secret:',
                'x-model="test_secret_key"',
                'x-model="live_secret_key"',
            ] as $forbidden
        ) {
            self::assertStringNotContainsString($forbidden, $stripe);
        }

        foreach (
            [
                'name="paypal[secret_key]"',
                'sandbox_secret_key:',
                'live_secret_key:',
                'x-model="sandbox_secret_key"',
                'x-model="live_secret_key"',
            ] as $forbidden
        ) {
            self::assertStringNotContainsString($forbidden, $paypal);
        }

        self::assertStringContainsString(
            'name="stripe[live][secret_key]"',
            $stripe
        );
        self::assertStringContainsString(
            'name="stripe[test][secret_key]"',
            $stripe
        );
        self::assertStringContainsString(
            'name="paypal[live][secret_key]"',
            $paypal
        );
        self::assertStringContainsString(
            'name="paypal[sandbox][secret_key]"',
            $paypal
        );
        self::assertStringContainsString(
            "config|json_encode|e('html_attr')",
            $stripe
        );
        self::assertStringContainsString(
            "config|json_encode|e('html_attr')",
            $paypal
        );
    }

    public function testPaymentRuntimeUsesNestedModeSpecificOptionsOnly(): void
    {
        $files = [
            'src/Billing/Infrastructure/Payments/Gateways/Stripe/Client.php',
            'src/Billing/Infrastructure/Payments/Gateways/Stripe/WebhookRequestHandler.php',
            'src/Billing/Infrastructure/Payments/Gateways/PayPal/Client.php',
            'src/Billing/Infrastructure/Payments/Gateways/PayPal/WebhookRequestHandler.php',
        ];
        $source = implode("\n", array_map(
            fn (string $file): string => $this->readProjectFile($file),
            $files
        ));

        foreach (
            [
                "option.stripe.secret_key'",
                "option.stripe.webhook_secret'",
                "option.paypal.client_id'",
                "option.paypal.secret_key'",
                "option.paypal.webhook_id'",
            ] as $flatOption
        ) {
            self::assertStringNotContainsString($flatOption, $source);
        }

        self::assertStringContainsString(
            "option.stripe.live.secret_key'",
            $source
        );
        self::assertStringContainsString(
            "option.paypal.sandbox.secret_key'",
            $source
        );
    }

    public function testSpecializedOptionRoutesUseTheSharedSecretPreserver(): void
    {
        $handlers = [
            'SaveOpenAiOptionsRequestHandler.php',
            'SaveElevenLabsOptionsRequestHandler.php',
            'SaveStabilityAiOptionsRequestHandler.php',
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

    public function testModelRegistrySecretsAreMaskedAndPreservedOutsideXData(): void
    {
        $llmTemplate = $this->readProjectFile(
            'resources/views/templates/admin/settings/llms.twig'
        );
        $ollamaTemplate = $this->readProjectFile(
            'resources/views/templates/admin/settings/ollama.twig'
        );
        $viewMiddleware = $this->readProjectFile(
            'src/Presentation/Middlewares/ViewMiddleware.php'
        );
        $settingsHandler = $this->readProjectFile(
            'src/Presentation/RequestHandlers/Admin/SettingsRequestHandler.php'
        );
        $llmView = $this->readProjectFile(
            'src/Presentation/RequestHandlers/Admin/LlmServerView.php'
        );
        $saveHandler = $this->readProjectFile(
            'src/Presentation/RequestHandlers/Admin/Api/Options/LlmConfigApi.php'
        );

        self::assertStringNotContainsString(
            'config.model.registry.directory',
            $llmTemplate
        );
        self::assertStringNotContainsString(
            'config.model.registry.directory',
            $ollamaTemplate
        );
        self::assertStringNotContainsString('hidden-in-demo', $llmTemplate);
        self::assertStringNotContainsString('llms.key', $llmTemplate);
        self::assertStringContainsString('x-model="llm.api_key"', $llmTemplate);
        self::assertStringContainsString('->maskConfig(', $viewMiddleware);
        self::assertStringContainsString('->maskService($service)', $settingsHandler);
        self::assertStringContainsString('->maskService($llm[0])', $llmView);
        self::assertStringContainsString('->preserveSubmission(', $saveHandler);
    }

    private function readProjectFile(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 3) . '/' . $path);
        self::assertIsString($contents);

        return $contents;
    }
}
