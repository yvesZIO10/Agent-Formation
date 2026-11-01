<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class AccountMenuVisibilityTemplateTest extends TestCase
{
    public function testRegularUserDoesNotReceiveEmptyAdminSectionsOrDividers(): void
    {
        $html = $this->renderMenu('user');

        self::assertStringNotContainsString('Switch to admin', $html);
        self::assertStringNotContainsString('Admin API Docs', $html);
        self::assertDoesNotMatchRegularExpression('/<ul[^>]*>\s*<\/ul>/', $html);
        self::assertSame(1, substr_count(
            $html,
            '<hr class="border-t border-line-dimmed">'
        ));
    }

    public function testRegularUserStillReceivesConfiguredPublicPolicies(): void
    {
        $html = $this->renderMenu('user', ['tos' => '/terms']);

        self::assertStringContainsString('Terms of services', $html);
        self::assertStringNotContainsString('Admin API Docs', $html);
        self::assertSame(2, substr_count(
            $html,
            '<hr class="border-t border-line-dimmed">'
        ));
    }

    public function testAdministratorKeepsAdminSections(): void
    {
        $html = $this->renderMenu('admin');

        self::assertStringContainsString('Switch to admin', $html);
        self::assertStringContainsString('Admin API Docs', $html);
        self::assertSame(3, substr_count(
            $html,
            '<hr class="border-t border-line-dimmed">'
        ));
    }

    /** @param array<string,string> $policies */
    private function renderMenu(string $role, array $policies = []): string
    {
        $root = dirname(__DIR__, 3);
        $twig = new Environment(new FilesystemLoader($root . '/resources/views'), [
            'strict_variables' => true,
        ]);
        $twig->addFunction(new TwigFunction(
            '__',
            static fn (string $message): string => $message
        ));
        $twig->addFunction(new TwigFunction(
            'p__',
            static fn (string $context, string $message): string => $message
        ));

        return $twig->render('snippets/account-menu.twig', [
            'user' => [
                'role' => $role,
                'first_name' => 'Taylor',
                'last_name' => 'User',
                'email' => 'taylor@example.test',
                'avatar' => null,
                'subscription' => null,
            ],
            'workspace' => [
                'name' => 'Taylor workspace',
                'subscription' => [
                    'plan' => [
                        'title' => 'Pro',
                        'config' => [
                            'coach' => ['is_enabled' => false],
                        ],
                    ],
                ],
            ],
            'option' => [
                'features' => [
                    'coach' => ['is_enabled' => false],
                ],
                'affiliates' => ['is_enabled' => false],
                'policies' => $policies,
            ],
            'view_namespace' => 'app',
        ]);
    }
}
