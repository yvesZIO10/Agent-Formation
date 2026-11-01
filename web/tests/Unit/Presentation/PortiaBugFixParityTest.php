<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;

final class PortiaBugFixParityTest extends TestCase
{
    public function testConversationMigrationKeepsChatGptImportsResumable(): void
    {
        $source = $this->read(
            'src/Import/Infrastructure/Listeners/ProcessImportJobs.php'
        );

        self::assertStringContainsString('$adapter->prepare($job);', $source);
        self::assertStringContainsString('$offset = $job->getProcessedCount();', $source);
        self::assertStringContainsString(
            '$adapter->parse($job, $offset, self::BATCH_SIZE)',
            $source
        );
        self::assertStringContainsString('elseif (is_string($conversation))', $source);
        self::assertStringContainsString('$meta[\'_original_id\']', $source);
        self::assertStringContainsString('$adapter->cleanup($job);', $source);
    }

    public function testNewModelModalResetsAndValidatesItsWizardState(): void
    {
        $source = $this->read('resources/assets/js/admin/settings.js');

        self::assertStringContainsString('openNewModelModal() {', $source);
        self::assertStringContainsString('this.isEditMode = false;', $source);
        self::assertStringContainsString('this.stepCount = 1;', $source);
        self::assertStringContainsString(
            'this.model = { config: {}, specs: {}, attributes: {}, provider: {}, capabilities: {} };',
            $source
        );
        self::assertStringContainsString('this.service?.custom && !this.isEditMode', $source);
        self::assertStringContainsString('canProceedModelStep()', $source);
        self::assertStringContainsString('form.checkValidity()', $source);
        self::assertStringContainsString('form.reportValidity()', $source);
    }

    public function testEveryNewPasswordBoundaryRequiresAtLeastEightCharacters(): void
    {
        foreach ([
            'src/Presentation/RequestHandlers/Api/Auth/SignupRequestHandler.php',
            'src/Presentation/Security/PasswordResetRequestGuard.php',
            'src/Presentation/RequestHandlers/Api/Account/ChangePasswordRequestHandler.php',
            'src/Presentation/RequestHandlers/Admin/Api/Users/CreateUserRequestHandler.php',
        ] as $relativePath) {
            self::assertStringContainsString(
                'min:8',
                $this->read($relativePath),
                $relativePath
            );
        }
    }

    private function read(string $relativePath): string
    {
        return file_get_contents(dirname(__DIR__, 3) . '/' . $relativePath) ?: '';
    }
}
