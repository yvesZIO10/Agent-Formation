<?php

declare(strict_types=1);

namespace Tests\Unit\Watch\Security;

use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;
use Tests\Support\ImmediateWatchQuotaTransaction;
use Watch\Application\CommandHandlers\CreateWatchCommandHandler;
use Watch\Application\CommandHandlers\UpdateWatchCommandHandler;
use Watch\Application\Commands\CreateWatchCommand;
use Watch\Application\Commands\CreateWatchOptions;
use Watch\Application\Commands\UpdateWatchCommand;
use Watch\Application\Commands\UpdateWatchOptions;
use Watch\Application\Services\WatchQuotaPolicy;
use Watch\Domain\Entities\WatchSourceEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Watch\Domain\Repositories\WatchSourceRepositoryInterface;
use Watch\Domain\ValueObjects\WatchMode;
use Watch\Infrastructure\Security\WatchUrlGuard;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

final class WatchPrimarySourcePolicyTest extends TestCase
{
    /** @dataProvider sourceConfigurations */
    public function testOnlyExplicitlyConfiguredMonitoredUrlIsPrimary(array $config, bool $expectedPrimary): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $source = null;
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->method('add')->willReturn($watches);
        $sources = $this->createMock(WatchSourceRepositoryInterface::class);
        $sources->method('add')->willReturnCallback(
            function (WatchSourceEntity $entity) use (&$source, $sources): WatchSourceRepositoryInterface {
                $source = $entity;
                return $sources;
            }
        );
        $handler = new CreateWatchCommandHandler(
            $watches,
            $sources,
            $this->guard(),
            $this->policy($watches),
        );

        $watch = $handler->handle(new CreateWatchCommand(
            $folder,
            $user,
            'Source connue',
            WatchMode::URL,
            null,
            ['https://official.example/notices'],
            new CreateWatchOptions(['config' => $config]),
        ));

        self::assertInstanceOf(WatchSourceEntity::class, $source);
        self::assertSame($expectedPrimary, $source->isPrimary());
        $expectedUrls = $expectedPrimary ? ['https://official.example/notices'] : [];
        self::assertSame($expectedUrls, $watch->getConfig()['primary_urls']);
    }

    public function sourceConfigurations(): iterable
    {
        yield 'known is not necessarily official' => [[], false];
        yield 'explicit official source' => [['primary_urls' => ['https://official.example/notices']], true];
    }

    public function testPrimaryUrlMustAlsoBeMonitored(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $handler = new CreateWatchCommandHandler(
            $this->createMock(WatchRepositoryInterface::class),
            $this->createMock(WatchSourceRepositoryInterface::class),
            $this->guard(),
            $this->policy($this->createMock(WatchRepositoryInterface::class)),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Chaque source officielle doit aussi figurer parmi les URL surveillées.');
        $handler->handle(new CreateWatchCommand(
            $folder,
            $user,
            'Source incoherente',
            WatchMode::URL,
            null,
            ['https://news.example/article'],
            new CreateWatchOptions([
                'config' => ['primary_urls' => ['https://official.example/notices']],
            ]),
        ));
    }

    public function testPatchSynchronizesPrimaryConfigurationAndSourceState(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Veille', $user);
        $watch = new \Watch\Domain\Entities\WatchEntity($workspace, $folder, $user, 'Source connue', WatchMode::URL);
        $source = new WatchSourceEntity(
            $watch,
            \Watch\Domain\ValueObjects\WatchSourceKind::URL,
            'https://official.example/notices',
        );
        $watches = $this->createMock(WatchRepositoryInterface::class);
        $watches->expects(self::once())->method('flush');
        $sources = $this->createMock(WatchSourceRepositoryInterface::class);
        $sources->method('filterByWatch')->willReturn($sources);
        $sources->method('getIterator')->willReturn(new \ArrayIterator([$source]));

        $updated = (new UpdateWatchCommandHandler(
            $watches,
            $sources,
            $this->guard(),
            $this->policy($watches),
        ))->handle(
            new UpdateWatchCommand($watch, new UpdateWatchOptions([
                'config' => ['primary_urls' => ['https://official.example/notices']],
            ])),
        );

        self::assertTrue($source->isPrimary());
        self::assertSame(['https://official.example/notices'], $updated->getConfig()['primary_urls']);
    }

    private function guard(): WatchUrlGuard
    {
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
        return new WatchUrlGuard(new WebResearchUrlGuard($resolver));
    }

    private function policy(WatchRepositoryInterface $watches): WatchQuotaPolicy
    {
        return new WatchQuotaPolicy($watches, new ImmediateWatchQuotaTransaction());
    }
}
