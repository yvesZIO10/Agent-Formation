<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\xAi\VideoService;
use Ai\Infrastructure\Services\xAi\VideoUploadProcessor;
use Ai\Infrastructure\Services\xAi\WebhookRequestHandler;
use Billing\Domain\Services\BillingService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Presentation\Exceptions\HttpException;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class XAiWebhookSecurityTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';
    private const SECRET = 'xai-webhook-secret';

    public function testWebhookIsFailClosedWhenFeatureFlagIsOff(): void
    {
        $handler = new WebhookRequestHandler(
            $this->createMock(Dispatcher::class),
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            self::SECRET,
            false,
        );

        $this->expectHttpStatus(StatusCode::SERVICE_UNAVAILABLE);
        $handler->handle($this->signedRequest(self::mp4Bytes()));
    }

    public function testWebhookRejectsMissingSecretFailClosed(): void
    {
        $handler = new WebhookRequestHandler(
            $this->createMock(Dispatcher::class),
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            null,
            true,
        );

        $this->expectHttpStatus(StatusCode::SERVICE_UNAVAILABLE);
        $handler->handle($this->signedRequest(self::mp4Bytes()));
    }

    public function testWebhookRejectsOversizedDeclaredBodyBeforeDispatch(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new WebhookRequestHandler(
            $dispatcher,
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            self::SECRET,
            true,
        );
        $request = $this->signedRequest(self::mp4Bytes())->withHeader(
            'Content-Length',
            (string) (129 * 1024 * 1024),
        );

        $this->expectHttpStatus(StatusCode::PAYLOAD_TOO_LARGE);
        $handler->handle($request);
    }

    public function testWebhookRejectsSpoofedMp4BytesBeforeDispatch(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new WebhookRequestHandler(
            $dispatcher,
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            self::SECRET,
            true,
        );

        $this->expectHttpStatus(StatusCode::BAD_REQUEST);
        $handler->handle($this->signedRequest('<html>not video</html>'));
    }

    public function testWebhookRejectsUnexpectedMimeBeforeDispatch(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = new WebhookRequestHandler(
            $dispatcher,
            $this->createMock(ContainerInterface::class),
            $this->createMock(EntityManagerInterface::class),
            self::SECRET,
            true,
        );
        $request = $this->signedRequest(self::mp4Bytes())->withHeader(
            'Content-Type',
            'text/html',
        );

        $this->expectHttpStatus(StatusCode::BAD_REQUEST);
        $handler->handle($request);
    }

    public function testConcurrentCompletedUploadIsRecheckedUnderWriteLock(): void
    {
        $entity = $this->video(State::PROCESSING);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($entity);
        $processor = $this->getMockBuilder(VideoUploadProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $processor->expects(self::never())->method('__invoke');
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('get');
        $em = $this->transactionalEntityManager();
        $em
            ->expects(self::once())
            ->method('refresh')
            ->with($entity, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(
                static fn() => $entity->setState(State::COMPLETED),
            );

        $handler = new WebhookRequestHandler(
            $dispatcher,
            $container,
            $em,
            self::SECRET,
            true,
        );
        $response = $handler->handle($this->signedRequest(self::mp4Bytes()));

        self::assertSame(204, $response->getStatusCode());
    }

    public function testValidUploadIsProcessedOnlyAfterWriteLock(): void
    {
        $entity = $this->video(State::PROCESSING);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->method('dispatch')->willReturn($entity);
        $locked = false;
        $processor = $this->getMockBuilder(VideoUploadProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $processor
            ->expects(self::once())
            ->method('__invoke')
            ->with($entity, self::mp4Bytes())
            ->willReturnCallback(static function () use (&$locked): void {
                self::assertTrue($locked);
            });
        $container = $this->createMock(ContainerInterface::class);
        $container
            ->expects(self::once())
            ->method('get')
            ->with(VideoUploadProcessor::class)
            ->willReturn($processor);
        $em = $this->transactionalEntityManager();
        $em
            ->expects(self::once())
            ->method('refresh')
            ->with($entity, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$locked): void {
                $locked = true;
            });

        $handler = new WebhookRequestHandler(
            $dispatcher,
            $container,
            $em,
            self::SECRET,
            true,
        );
        $handler->handle($this->signedRequest(self::mp4Bytes()));

        self::assertNotSame('', (string) $entity->getMeta('xai_upload_digest'));
    }

    public function testProcessorDoesNotReplayStorageOrBilling(): void
    {
        $entity = $this->video(State::PROCESSING);
        $entity->addMeta('xai_cost_calculated', true);
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('video/output.mp4');
        $cdn->method('getAdapterLookupKey')->willReturn('test');
        $cdn->method('getUrl')->willReturn(
            'https://cdn.avatawork.test/video/output.mp4',
        );
        $cdn
            ->expects(self::once())
            ->method('write')
            ->with('video/output.mp4', self::mp4Bytes());
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('release');
        $billing->expects(self::never())->method('consume');
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->expects(self::never())->method('calculate');
        $processor = new VideoUploadProcessor($cdn, $calculator, $billing);

        $processor($entity, self::mp4Bytes());
        $processor($entity, self::mp4Bytes());

        self::assertSame(State::UNREAD, $entity->getState());
        self::assertTrue((bool) $entity->getMeta('xai_upload_processed'));
    }

    public function testSignedUploadUrlUsesCanonicalHttpsOrigin(): void
    {
        $service = (new ReflectionClass(VideoService::class))
            ->newInstanceWithoutConstructor();
        $class = new ReflectionClass(VideoService::class);
        foreach (
            [
            'webhookSecret' => self::SECRET,
            'publicUrls' => new CanonicalPublicUrl(
                'app.avatawork.test',
                true,
            ),
            ] as $property => $value
        ) {
            $reflection = $class->getProperty($property);
            $reflection->setAccessible(true);
            $reflection->setValue($service, $value);
        }
        $method = new ReflectionMethod(VideoService::class, 'buildSignedUploadUrl');
        $method->setAccessible(true);

        $url = $method->invoke($service, $this->video(State::PROCESSING));

        self::assertIsString($url);
        self::assertStringStartsWith(
            'https://app.avatawork.test/webhooks/xai/',
            $url,
        );
        self::assertStringContainsString('?sig=', $url);
        self::assertStringContainsString('&t=', $url);
    }

    private function expectHttpStatus(StatusCode $status): void
    {
        $this->expectException(HttpException::class);
        $this->expectExceptionCode($status->value);
    }

    private function signedRequest(string $body)
    {
        $timestamp = (string) time();
        $signature = base64_encode(hash_hmac(
            'sha256',
            self::ID . '|' . $timestamp,
            self::SECRET,
            true,
        ));

        return (new ServerRequestFactory())
            ->createServerRequest('PUT', '/webhooks/xai/' . self::ID)
            ->withAttribute('id', self::ID)
            ->withQueryParams(['sig' => $signature, 't' => $timestamp])
            ->withHeader('Content-Type', 'video/mp4')
            ->withBody((new StreamFactory())->createStream($body));
    }

    /** @return EntityManagerInterface&MockObject */
    private function transactionalEntityManager(): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em
            ->expects(self::once())
            ->method('wrapInTransaction')
            ->willReturnCallback(
                static fn(callable $callback): mixed => $callback(),
            );

        return $em;
    }

    private function video(State $state): VideoEntity
    {
        $entity = new VideoEntity(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('xai/grok-imagine-video'),
        );
        $entity->setState($state);

        return $entity;
    }

    private static function mp4Bytes(): string
    {
        return pack('N', 20)
            . 'ftyp'
            . 'isom'
            . pack('N', 0)
            . 'isom'
            . pack('N', 8)
            . 'mdat';
    }
}
