<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\OpenAi\Client;
use Ai\Infrastructure\Services\OpenAi\OpenAiProviderTools;
use Ai\Infrastructure\Services\OpenAi\OpenAiStoredFileFactory;
use Ai\Infrastructure\Services\OpenAi\OpenAiThumbnailDecoder;
use Ai\Infrastructure\Services\OpenAi\OpenAiVideoAssetStore;
use Ai\Infrastructure\Services\OpenAi\OpenAiVideoDetailsReader;
use Ai\Infrastructure\Services\OpenAi\OpenAiWebhookBodyReader;
use Ai\Infrastructure\Services\OpenAi\OpenAiWebhookDelivery;
use Ai\Infrastructure\Services\OpenAi\OpenAiWebhookRejectionLogger;
use Ai\Infrastructure\Services\OpenAi\OpenAiWebhookVerifier;
use Ai\Infrastructure\Services\OpenAi\OpenAiWebhookVideoStore;
use Ai\Infrastructure\Services\OpenAi\VideoWebhookProcessor;
use Ai\Infrastructure\Services\OpenAi\WebhookRequestHandler;
use Billing\Domain\Services\BillingService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use Presentation\Validation\StandardWebhook;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use UnexpectedValueException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class OpenAiWebhookSecurityTest extends TestCase
{
    private const RAW_SECRET = '0123456789abcdef0123456789abcdef';

    public function testVerifierRejectsMissingOrInvalidSecret(): void
    {
        foreach ([null, '', 'whsec_not-valid-base64!'] as $secret) {
            try {
                new StandardWebhook($secret);
                self::fail('Invalid webhook secret was accepted.');
            } catch (UnexpectedValueException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testVerifierAcceptsStrictSignedJson(): void
    {
        $timestamp = time();
        $body = $this->payload();
        $request = $this->signedRequest($body, 'msg_valid', $timestamp);

        $verified = (new StandardWebhook($this->configuredSecret()))->verify(
            $request,
            $body,
            $timestamp,
        );

        self::assertSame('video.completed', $verified->type ?? null);
        self::assertSame('video_test_1', $verified->data->id ?? null);
    }

    public function testVerifierRejectsMalformedBase64Signature(): void
    {
        $timestamp = time();
        $body = $this->payload();
        $request = $this->signedRequest($body, 'msg_invalid', $timestamp)
            ->withHeader('webhook-signature', 'v1,%%%not-base64%%%');

        $this->expectException(UnexpectedValueException::class);
        (new StandardWebhook($this->configuredSecret()))->verify(
            $request,
            $body,
            $timestamp,
        );
    }

    public function testHandlerIsFailClosedWhenProviderWebhooksAreDisabled(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');

        $handler = $this->handler(
            $dispatcher,
            $this->createMock(EntityManagerInterface::class),
            $this->processorMock(),
            false,
            $this->configuredSecret(),
        );

        try {
            $handler->handle(new ServerRequest());
            self::fail('Disabled provider webhooks were accepted.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::SERVICE_UNAVAILABLE, $error->statusCode);
        }
    }

    public function testHandlerRejectsStreamingBodyAboveLimit(): void
    {
        $body = str_repeat('x', 1024 * 1024 + 1);
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = $this->handler(
            $dispatcher,
            $this->createMock(EntityManagerInterface::class),
            $this->processorMock(),
            true,
            $this->configuredSecret(),
        );

        try {
            $handler->handle($this->signedRequest($body, 'msg_large', time()));
            self::fail('Oversized webhook body was accepted.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::PAYLOAD_TOO_LARGE, $error->statusCode);
        }
    }

    /**
     * @dataProvider unsafeContentLengthProvider
     */
    public function testHandlerRejectsUnsafeContentLengthBeforeDelivery(
        string $contentLength,
        StatusCode $expectedStatus,
    ): void {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $handler = $this->handler(
            $dispatcher,
            $this->createMock(EntityManagerInterface::class),
            $this->processorMock(),
            true,
            $this->configuredSecret(),
        );
        $request = $this->signedRequest(
            $this->payload(),
            'msg_content_length',
            time(),
        )->withHeader('Content-Length', $contentLength);

        try {
            $handler->handle($request);
            self::fail('Unsafe Content-Length was accepted.');
        } catch (HttpException $error) {
            self::assertSame($expectedStatus, $error->statusCode);
        }
    }

    /** @return iterable<string,array{string,StatusCode}> */
    public static function unsafeContentLengthProvider(): iterable
    {
        yield 'invalid' => ['1048576x', StatusCode::BAD_REQUEST];
        yield 'oversized' => ['1048577', StatusCode::PAYLOAD_TOO_LARGE];
    }

    public function testReplayIsDurablyIgnoredUnderDatabaseLock(): void
    {
        $entity = $this->video();
        $entity->setState(State::PROCESSING);
        $locked = false;

        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::exactly(2))->method('dispatch')->willReturn($entity);

        $processor = $this->processorMock();
        $processor->expects(self::once())
            ->method('__invoke')
            ->with($entity, self::isInstanceOf(\stdClass::class))
            ->willReturnCallback(static function (
                VideoEntity $item,
            ) use (&$locked): void {
                self::assertTrue($locked);
                self::assertSame(State::PROCESSING, $item->getState());
            });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::exactly(2))
            ->method('wrapInTransaction')
            ->willReturnCallback(
                static fn(callable $callback): mixed => $callback($em),
            );
        $em->expects(self::exactly(2))
            ->method('refresh')
            ->with($entity, LockMode::PESSIMISTIC_WRITE)
            ->willReturnCallback(static function () use (&$locked): void {
                $locked = true;
            });

        $handler = $this->handler(
            $dispatcher,
            $em,
            $processor,
            true,
            $this->configuredSecret(),
        );
        $timestamp = time();

        self::assertSame(
            204,
            $handler->handle(
                $this->signedRequest(
                    '{"type":"video.failed","data":{"id":"video_test_1"}}',
                    'msg_replay',
                    $timestamp,
                ),
            )->getStatusCode(),
        );
        self::assertSame(
            204,
            $handler->handle(
                $this->signedRequest($this->payload(), 'msg_replay', $timestamp),
            )->getStatusCode(),
        );
        self::assertCount(1, $entity->getMeta('openai_webhook_digests'));
    }

    public function testProcessorRejectsDeclaredOversizedVideoBeforeStorage(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                $this->response('{"size":"1280x720","seconds":4}', 'application/json'),
                $this->response(
                    '',
                    'video/mp4',
                    (string) (128 * 1024 * 1024 + 1),
                ),
            );
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        $this->expectException(ApiException::class);
        ($this->processor($client, $cdn))(
            $this->video(),
            $this->decodedPayload(),
        );
    }

    public function testProcessorRejectsSpoofedVideoMimeBeforeStorage(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(2))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                $this->response('{"size":"1280x720","seconds":4}', 'application/json'),
                $this->response('<html>not a video</html>', 'video/mp4'),
            );
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');

        $this->expectException(ApiException::class);
        ($this->processor($client, $cdn))(
            $this->video(),
            $this->decodedPayload(),
        );
    }

    public function testProcessorDeletesVideoWhenThumbnailValidationFails(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::exactly(3))
            ->method('sendRequest')
            ->willReturnOnConsecutiveCalls(
                $this->response(
                    '{"size":"1280x720","seconds":4}',
                    'application/json',
                ),
                $this->response(self::mp4Bytes(), 'video/mp4'),
                $this->response('<html>not an image</html>', 'image/png'),
            );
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
        $cdn
            ->expects(self::once())
            ->method('delete')
            ->with('video/output.mp4');

        $this->expectException(ApiException::class);
        ($this->processor($client, $cdn))(
            $this->video(),
            $this->decodedPayload(),
        );
    }

    public function testFailedVideoReleasesReservationWithoutConsumption(): void
    {
        $client = $this->createMock(Client::class);
        $client->expects(self::once())
            ->method('sendRequest')
            ->willReturn($this->response(
                '{"error":{"message":"provider failure"}}',
                'application/json',
            ));
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->expects(self::never())->method('write');
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->expects(self::never())->method('calculate');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())->method('release');
        $billing->expects(self::never())->method('consume');
        $video = $this->video();
        $payload = json_decode(
            '{"type":"video.failed","data":{"id":"video_test_1"}}',
            false,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertInstanceOf(\stdClass::class, $payload);

        ($this->processor($client, $cdn, $calculator, $billing))(
            $video,
            $payload,
        );

        self::assertSame(State::FAILED, $video->getState());
        self::assertSame('provider failure', $video->getMeta('failure_reason'));
    }

    private function configuredSecret(): string
    {
        return 'whsec_' . base64_encode(self::RAW_SECRET);
    }

    private function payload(): string
    {
        return '{"type":"video.completed","data":{"id":"video_test_1"}}';
    }

    private function decodedPayload(): \stdClass
    {
        /** @var \stdClass */
        return json_decode($this->payload(), false, flags: JSON_THROW_ON_ERROR);
    }

    private function signedRequest(
        string $body,
        string $messageId,
        int $timestamp,
    ): ServerRequest {
        $signature = base64_encode(hash_hmac(
            'sha256',
            $messageId . '.' . $timestamp . '.' . $body,
            self::RAW_SECRET,
            true,
        ));

        return (new ServerRequest())
            ->withHeader('webhook-id', $messageId)
            ->withHeader('webhook-timestamp', (string) $timestamp)
            ->withHeader('webhook-signature', 'v1,' . $signature)
            ->withBody((new StreamFactory())->createStream($body));
    }

    private function processorMock(): VideoWebhookProcessor&MockObject
    {
        return $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
    }

    private function processor(
        Client $client,
        CdnInterface $cdn,
        ?CostCalculator $calculator = null,
        ?BillingService $billing = null,
    ): VideoWebhookProcessor {
        $tools = new OpenAiProviderTools();

        return new VideoWebhookProcessor(
            new OpenAiVideoDetailsReader($client, $tools),
            new OpenAiVideoAssetStore(
                $client,
                $cdn,
                $tools,
                new OpenAiStoredFileFactory($cdn),
                new OpenAiThumbnailDecoder($tools),
            ),
            $calculator ?? $this->createMock(CostCalculator::class),
            $billing ?? $this->createMock(BillingService::class),
        );
    }

    private function handler(
        Dispatcher $dispatcher,
        EntityManagerInterface $entityManager,
        VideoWebhookProcessor $processor,
        bool $enabled,
        ?string $secret,
    ): WebhookRequestHandler {
        $rejections = new OpenAiWebhookRejectionLogger();
        $verifier = new OpenAiWebhookVerifier(
            new OpenAiWebhookBodyReader($rejections),
            $rejections,
            $enabled,
            $secret,
        );
        $delivery = new OpenAiWebhookDelivery(
            new OpenAiWebhookVideoStore($dispatcher, $entityManager),
            $processor,
            $rejections,
        );

        return new WebhookRequestHandler($verifier, $delivery);
    }

    private function video(): VideoEntity
    {
        return new VideoEntity(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('openai/video-test'),
        );
    }

    private function response(
        string $body,
        string $contentType,
        ?string $contentLength = null,
    ): Response {
        $response = (new Response())->withHeader('Content-Type', $contentType);
        if ($contentLength !== null) {
            $response = $response->withHeader('Content-Length', $contentLength);
        }
        $response->getBody()->write($body);
        $response->getBody()->rewind();

        return $response;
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
