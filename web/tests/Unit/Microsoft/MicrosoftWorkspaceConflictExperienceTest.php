<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use PHPUnit\Framework\TestCase;

final class MicrosoftWorkspaceConflictExperienceTest extends TestCase
{
    public function testDuplicateMicrosoftAccountHasAPlainLanguageRecoveryPath(): void
    {
        $template = file_get_contents(
            dirname(__DIR__, 3) . '/resources/views/templates/app/workspace/microsoft-setup.twig',
        );

        self::assertIsString($template);
        self::assertStringContainsString(
            'This Microsoft account is already used in Avatawork',
            $template,
        );
        self::assertStringContainsString(
            'Avatawork account currently signed in:',
            $template,
        );
        self::assertStringContainsString(
            'Try again with another Microsoft account',
            $template,
        );
        self::assertStringContainsString(
            'Sign in to that Avatawork account, then choose the right workspace, or try again with another Microsoft account.',
            $template,
        );
    }
}
