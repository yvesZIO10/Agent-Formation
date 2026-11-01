<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Application;
use Doctrine\DBAL\Driver\Exception as DriverExceptionInterface;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Easy\Container\Container;
use Exception;
use Option\Infrastructure\Security\OptionStorageException;
use Option\Domain\Repositories\OptionRepositoryInterface;
use Option\Infrastructure\OptionModuleBootstrapper;
use Option\Infrastructure\OptionResolver;
use Option\Infrastructure\Repositories\DoctrineOrm\OptionRepository;
use PHPUnit\Framework\TestCase;

final class OptionModuleBootstrapperTest extends TestCase
{
    public function testProductionBootPerformsStrictStorageVerification(): void
    {
        $application = $this->createMock(Application::class);
        $application
            ->expects(self::once())
            ->method('set')
            ->with(OptionRepositoryInterface::class, OptionRepository::class)
            ->willReturnSelf();
        $container = $this->createMock(Container::class);
        $container
            ->expects(self::once())
            ->method('pushResolver')
            ->willReturnSelf();
        $resolver = $this->createMock(OptionResolver::class);
        $resolver->expects(self::once())->method('verifyStorage');

        (new OptionModuleBootstrapper(
            $application,
            $container,
            $resolver,
            'prod',
        ))->bootstrap();
    }

    public function testAdminSettingsWinOverDotenvAndEmptyOnesKeepIt(): void
    {
        $previous = $_ENV['PRIVACY_RETENTION_POLICY_VERSION'] ?? null;
        $_ENV['PRIVACY_RETENTION_POLICY_VERSION'] = 'server-v1';
        try {
            $resolver = $this->createMock(OptionResolver::class);
            $resolver->method('resolve')->willReturn(null);
            $this->boot($resolver);
            self::assertSame('server-v1', env('PRIVACY_RETENTION_POLICY_VERSION'));

            $resolver = $this->createMock(OptionResolver::class);
            $resolver->method('resolve')->willReturn('admin-v2');
            $this->boot($resolver);
            self::assertSame('admin-v2', env('PRIVACY_RETENTION_POLICY_VERSION'));
        } finally {
            if ($previous === null) {
                unset($_ENV['PRIVACY_RETENTION_POLICY_VERSION']);
            } else {
                $_ENV['PRIVACY_RETENTION_POLICY_VERSION'] = $previous;
            }
        }
    }

    private function boot(OptionResolver $resolver): void
    {
        (new OptionModuleBootstrapper(
            $this->createMock(Application::class),
            $this->createMock(Container::class),
            $resolver,
            'dev',
        ))->bootstrap();
    }
}
