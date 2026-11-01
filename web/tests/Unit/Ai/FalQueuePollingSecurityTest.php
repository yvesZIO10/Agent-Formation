<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\FalAi\Client;
use Ai\Infrastructure\Services\FalAi\ImageGeneratorService;
use Ai\Infrastructure\Services\FalAi\ImageWebhookProcessor;
use Ai\Infrastructure\Services\FalAi\QueueItemSynchronizer;
use Ai\Infrastructure\Services\FalAi\VideoWebhookProcessor;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class FalQueuePollingSecurityTest extends TestCase
{
    public function testPollingAppliesProviderStateOnlyAfterDatabaseLock(): void
    {
        $entity = $this->image();
        $client = $this->clientWithStatus('IN_PROGRESS');
        $locked = false;
        $imageProcessor = $this->getMockBuilder(ImageWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $imageProcessor
            ->expects(self::once())
            ->method('__invoke')
            ->with($entity, self::isInstanceOf(\stdClass::class))
            ->willReturnCallback(static function () use (&$locked): void {
                self::assertTrue($locked);
            });
        $videoProcessor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $videoProcessor->expects(self::never())->method('__invoke');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(
                static fn(\Closure $callback): mixed => $callback(),
            );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em
            ->expects(self::once())
            ->method('refresh')
            ->with($entity, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$locked): void {
                $locked = true;
            });
        $em->expects(self::once())->method('flush');

        (new QueueItemSynchronizer(
            $client,
            $imageProcessor,
            $videoProcessor,
            $em,
        ))->sync($entity);
    }

    public function testConcurrentTerminalStatePreventsDuplicateEffects(): void
    {
        $entity = $this->image();
        $client = $this->clientWithStatus('IN_PROGRESS');
        $imageProcessor = $this->getMockBuilder(ImageWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $imageProcessor->expects(self::never())->method('__invoke');
        $videoProcessor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $videoProcessor->expects(self::never())->method('__invoke');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(
                static fn(\Closure $callback): mixed => $callback(),
            );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em
            ->expects(self::once())
            ->method('refresh')
            ->with($entity, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(
                static fn() => $entity->setState(State::FAILED),
            );
        $em->expects(self::never())->method('flush');

        (new QueueItemSynchronizer(
            $client,
            $imageProcessor,
            $videoProcessor,
            $em,
        ))->sync($entity);
    }

    public function testCompletedStatusWithTemporarilyMissingResultIsRetried(): void
    {
        $entity = $this->image();
        $status = new Response();
        $status->getBody()->write(json_encode([
            'request_id' => 'request-1',
            'status' => 'COMPLETED',
            'response_url' => 'https://queue.fal.run/model/requests/request-1',
        ], JSON_THROW_ON_ERROR));
        $status->getBody()->rewind();

        $client = $this->createMock(Client::class);
        $client
            ->expects(self::once())
            ->method('sendQueueRequest')
            ->with(
                'GET',
                'https://queue.fal.run/model/requests/request-1/status',
            )
            ->willReturn($status);
        $client
            ->expects(self::once())
            ->method('readQueueResult')
            ->with('https://queue.fal.run/model/requests/request-1')
            ->willReturn(null);

        $imageProcessor = $this->getMockBuilder(ImageWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $imageProcessor->expects(self::never())->method('__invoke');
        $videoProcessor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $videoProcessor->expects(self::never())->method('__invoke');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getConnection');

        $result = (new QueueItemSynchronizer(
            $client,
            $imageProcessor,
            $videoProcessor,
            $em,
        ))->sync($entity);

        self::assertSame($entity, $result);
        self::assertSame(State::QUEUED, $entity->getState());
        self::assertFalse($entity->hasMeta('failure_reason'));
    }

    public function testCompletedStatusWithPermanentResultErrorBecomesFailure(): void
    {
        $entity = $this->image();
        $status = new Response();
        $status->getBody()->write(json_encode([
            'request_id' => 'request-1',
            'status' => 'COMPLETED',
            'response_url' => 'https://queue.fal.run/model/requests/request-1/response',
        ], JSON_THROW_ON_ERROR));
        $status->getBody()->rewind();

        $client = $this->createMock(Client::class);
        $client
            ->expects(self::once())
            ->method('sendQueueRequest')
            ->with(
                'GET',
                'https://queue.fal.run/model/requests/request-1/status',
            )
            ->willReturn($status);
        $client
            ->expects(self::once())
            ->method('readQueueResult')
            ->with(
                'https://queue.fal.run/model/requests/request-1/response',
            )
            ->willReturn((object) [
                'status' => 'ERROR',
                'error' => 'Cette demande a été refusée par le contrôle de sécurité du modèle.',
                'error_type' => 'content_policy_violation',
            ]);

        $imageProcessor = $this->getMockBuilder(ImageWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $imageProcessor
            ->expects(self::once())
            ->method('__invoke')
            ->with(
                $entity,
                self::callback(static function (\stdClass $payload): bool {
                    self::assertSame('ERROR', $payload->status);
                    self::assertSame(
                        'content_policy_violation',
                        $payload->error_type,
                    );
                    self::assertStringContainsString(
                        'contrôle de sécurité',
                        $payload->error,
                    );

                    return true;
                }),
            )
            ->willReturnCallback(
                static fn(ImageEntity $item) => $item->setState(State::FAILED),
            );
        $videoProcessor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $videoProcessor->expects(self::never())->method('__invoke');

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(
                static fn(\Closure $callback): mixed => $callback(),
            );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em
            ->expects(self::once())
            ->method('refresh')
            ->with($entity, LockMode::PESSIMISTIC_WRITE);
        $em->expects(self::once())->method('flush');

        (new QueueItemSynchronizer(
            $client,
            $imageProcessor,
            $videoProcessor,
            $em,
        ))->sync($entity);

        self::assertSame(State::FAILED, $entity->getState());
    }

    public function testImageQueueRequestsAlwaysUseDurableProviderUrls(): void
    {
        $service = (new ReflectionClass(ImageGeneratorService::class))
            ->newInstanceWithoutConstructor();
        (new ReflectionProperty($service, 'checkSafety'))->setValue($service, true);
        $method = (new ReflectionClass(ImageGeneratorService::class))
            ->getMethod('buildRequestPayload');

        [, $payload] = $method->invoke(
            $service,
            ['config' => ['prompt' => true]],
            new Model('fal-ai/nano-banana-pro'),
            ['prompt' => 'A test image'],
        );

        self::assertArrayHasKey('sync_mode', $payload);
        self::assertFalse($payload['sync_mode']);
    }

    public function testPollingRollbackReloadsItemWithoutClosingSharedManager(): void
    {
        $entity = $this->image();
        $client = $this->clientWithStatus('IN_PROGRESS');
        $imageProcessor = $this->getMockBuilder(ImageWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $imageProcessor->expects(self::never())->method('__invoke');
        $videoProcessor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();

        $connection = $this->createMock(Connection::class);
        $connection
            ->expects(self::once())
            ->method('transactional')
            ->willReturnCallback(
                static fn(\Closure $callback): mixed => $callback(),
            );
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $em
            ->expects(self::once())
            ->method('refresh')
            ->willThrowException(new RuntimeException('temporary lock failure'));
        $em->method('isOpen')->willReturn(true);
        $em->expects(self::once())->method('clear');
        $em
            ->expects(self::once())
            ->method('find')
            ->with(
                \Ai\Domain\Entities\AbstractLibraryItemEntity::class,
                $entity->getId(),
            )
            ->willReturn($entity);

        $result = (new QueueItemSynchronizer(
            $client,
            $imageProcessor,
            $videoProcessor,
            $em,
        ))->sync($entity);

        self::assertSame($entity, $result);
    }

    private function image(): ImageEntity
    {
        $entity = new ImageEntity(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('fal-ai/test'),
        );
        $entity->addMeta('falai_id', 'request-1');
        $entity->addMeta(
            'falai_status_url',
            'https://queue.fal.run/model/requests/request-1/status',
        );
        $entity->setState(State::QUEUED);

        return $entity;
    }

    private function clientWithStatus(string $status): Client
    {
        $response = new Response();
        $response->getBody()->write(json_encode([
            'request_id' => 'request-1',
            'status' => $status,
            'response_url' => 'https://queue.fal.run/model/requests/request-1',
        ], JSON_THROW_ON_ERROR));
        $response->getBody()->rewind();

        $client = $this->createMock(Client::class);
        $client
            ->expects(self::once())
            ->method('sendQueueRequest')
            ->with(
                'GET',
                'https://queue.fal.run/model/requests/request-1/status',
            )
            ->willReturn($response);

        return $client;
    }
}
