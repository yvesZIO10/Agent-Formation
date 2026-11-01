<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\Luma\Client;
use Ai\Infrastructure\Services\Luma\ImageService as LumaImageService;
use Ai\Infrastructure\Services\Luma\QueueItemSynchronizer;
use Ai\Infrastructure\Services\Luma\VideoService as LumaVideoService;
use Ai\Infrastructure\Services\Luma\VideoWebhookProcessor;
use Ai\Infrastructure\Services\Luma\WebhookRequestHandler;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Presentation\Exceptions\HttpException;
use ReflectionClass;
use RuntimeException;
use Shared\Infrastructure\FileSystem\CdnInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class LumaPollingSecurityTest extends TestCase
{
    public function testSynchronizerPollsFixedApiPathAndProcessesMatchingId(): void
    {
        $generationId = 'generation-1';
        $payload = json_encode([
            'id' => $generationId,
            'state' => 'completed',
            'assets' => new \stdClass(),
        ], JSON_THROW_ON_ERROR);
        $response = new Response();
        $response->getBody()->write($payload);
        $response->getBody()->rewind();

        $client = $this->createMock(Client::class);
        $client
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                'GET',
                '/dream-machine/v1/generations/generation-1',
            )
            ->willReturn($response);
        $processor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $entity = $this->video($generationId);
        $locked = false;
        $processor
            ->expects(self::once())
            ->method('__invoke')
            ->with($entity, self::isInstanceOf(\stdClass::class))
            ->willReturnCallback(static function () use (&$locked): void {
                self::assertTrue($locked);
            });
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

        (new QueueItemSynchronizer($client, $processor, $em))->sync($entity);
    }

    public function testSynchronizerIgnoresMismatchedGenerationId(): void
    {
        $response = new Response();
        $response->getBody()->write(json_encode([
            'id' => 'another-generation',
            'state' => 'completed',
        ], JSON_THROW_ON_ERROR));
        $response->getBody()->rewind();
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willReturn($response);
        $processor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke'])
            ->getMock();
        $processor->expects(self::never())->method('__invoke');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');

        (new QueueItemSynchronizer($client, $processor, $em))->sync(
            $this->video('generation-1'),
        );
    }

    public function testConcurrentTerminalStateIsRecheckedUnderDatabaseLock(): void
    {
        $response = new Response();
        $response->getBody()->write(json_encode([
            'id' => 'generation-1',
            'state' => 'completed',
        ], JSON_THROW_ON_ERROR));
        $response->getBody()->rewind();
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willReturn($response);

        $entity = new VideoEntity(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/ray-2'),
        );
        $entity->addMeta('luma_id', 'generation-1');
        $entity->setState(State::QUEUED);

        $processor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__invoke', 'cleanupProviderInputs'])
            ->getMock();
        $processor->expects(self::never())->method('__invoke');
        $processor->expects(self::never())->method('cleanupProviderInputs');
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

        (new QueueItemSynchronizer($client, $processor, $em))->sync($entity);
    }

    public function testFailedGenerationDeletesTemporaryProviderInputs(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $model = new Model('luma/ray-2');
        $entity = new VideoEntity($workspace, $user, $model);
        $entity->addMeta('reserved_credit', 2.5);
        $entity->addMeta(
            'provider_input_object_keys',
            ['provider-input/luma/temporary/frame.png'],
        );

        $cdn = $this->createMock(CdnInterface::class);
        $cdn
            ->expects(self::once())
            ->method('delete')
            ->with('provider-input/luma/temporary/frame.png');
        $billing = $this->createMock(BillingService::class);
        $billing
            ->expects(self::once())
            ->method('release')
            ->with(
                $workspace,
                self::callback(
                    static fn(CreditCount $credit): bool => (float) $credit->value === 2.5,
                ),
                $model,
            );

        $processor = new VideoWebhookProcessor(
            $this->withoutConstructor(ProviderMediaFetcher::class),
            $cdn,
            $this->createMock(CostCalculator::class),
            $billing,
        );
        $processor($entity, (object) [
            'state' => 'failed',
            'failure_reason' => 'provider failed',
        ]);

        self::assertSame(State::FAILED, $entity->getState());
        self::assertSame('provider failed', $entity->getMeta('failure_reason'));
        self::assertFalse($entity->hasMeta('provider_input_object_keys'));
    }

    public function testTerminalCleanupRetryDoesNotPollOrReplayBilling(): void
    {
        $entity = new VideoEntity(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            new Model('luma/ray-2'),
        );
        $entity->addMeta('luma_id', 'generation-1');
        $entity->addMeta(
            'provider_input_object_keys',
            ['provider-input/luma/temporary/frame.png'],
        );
        $entity->setState(State::FAILED);

        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('sendRequest');
        $processor = $this->getMockBuilder(VideoWebhookProcessor::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['cleanupProviderInputs'])
            ->getMock();
        $processor
            ->expects(self::once())
            ->method('cleanupProviderInputs')
            ->with($entity);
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

        (new QueueItemSynchronizer($client, $processor, $em))->sync($entity);
    }

    public function testInvalidVideoCreationResponseDeletesTemporaryInput(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $model = new Model('luma/ray-2');
        $estimate = new CreditCount(1.25);

        $response = new Response();
        $response->getBody()->write('{}');
        $response->getBody()->rewind();
        $client = $this->createMock(Client::class);
        $client->method('sendRequest')->willReturn($response);

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('estimate')->with($model)->willReturn($estimate);
        $billing = $this->createMock(BillingService::class);
        $billing
            ->expects(self::once())
            ->method('reserve')
            ->with($workspace, $estimate, $model);
        $billing
            ->expects(self::once())
            ->method('release')
            ->with($workspace, $estimate, $model);
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('temporary/frame.png');
        $cdn->method('getUrl')->willReturn('https://cdn.test/temporary/frame.png');
        $cdn->expects(self::once())->method('write');
        $cdn
            ->expects(self::once())
            ->method('delete')
            ->with('provider-input/luma/temporary/frame.png');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $service = new LumaVideoService(
            $client,
            $calc,
            $cdn,
            $billing,
            $em,
        );

        $this->expectException(ApiException::class);
        $service->generateVideo($workspace, $user, $model, [
            'prompt' => 'A safe test prompt',
            'frames' => [$this->uploadedPng()],
        ]);
    }

    public function testImageProviderFailureDeletesTemporaryInputAndReservation(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $model = new Model('luma/photon-1');
        $estimate = new CreditCount(1.25);

        $client = $this->createMock(Client::class);
        $client
            ->method('sendRequest')
            ->willThrowException(new RuntimeException('provider unavailable'));
        $calc = $this->createMock(CostCalculator::class);
        $calc->method('estimate')->with($model)->willReturn($estimate);
        $billing = $this->createMock(BillingService::class);
        $billing
            ->expects(self::once())
            ->method('reserve')
            ->with($workspace, $estimate, $model);
        $billing
            ->expects(self::once())
            ->method('release')
            ->with($workspace, $estimate, $model);
        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->willReturn('temporary/frame.png');
        $cdn->method('getUrl')->willReturn('https://cdn.test/temporary/frame.png');
        $cdn->expects(self::once())->method('write');
        $cdn
            ->expects(self::once())
            ->method('delete')
            ->with('provider-input/luma/temporary/frame.png');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $service = new LumaImageService(
            $client,
            $this->withoutConstructor(ProviderMediaFetcher::class),
            $calc,
            $cdn,
            $billing,
            $em,
            true,
        );

        $this->expectException(RuntimeException::class);
        $service->generateImage($workspace, $user, $model, [
            'prompt' => 'A safe test prompt',
            'images' => [$this->uploadedPng()],
        ]);
    }

    /** @dataProvider webhookFeatureStates */
    public function testLumaWebhookIsFailClosedWithoutOfficialSignature(
        bool $featureEnabled,
    ): void {
        $handler = new WebhookRequestHandler($featureEnabled);
        $request = (new ServerRequestFactory())->createServerRequest(
            'POST',
            '/webhooks/luma/11111111-1111-4111-8111-111111111111',
        );

        try {
            $handler->handle($request);
            self::fail('Unsigned Luma callback must be rejected.');
        } catch (HttpException $error) {
            self::assertSame(StatusCode::SERVICE_UNAVAILABLE, $error->statusCode);
        }
    }

    /** @return iterable<string,array{bool}> */
    public static function webhookFeatureStates(): iterable
    {
        yield 'containment flag disabled' => [false];
        yield 'flag cannot bypass missing signature' => [true];
    }

    public function testReadItemHandlerInvokesLumaPollingAfterFalPolling(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3)
            . '/src/Presentation/RequestHandlers/Api/Library/ReadItemRequestHandler.php',
        );
        self::assertIsString($source);
        self::assertStringContainsString(
            'private LumaQueueItemSynchronizer $lumaSyncer',
            $source,
        );
        self::assertMatchesRegularExpression(
            '/\$item = \$this->falAiSyncer->sync\(\$item\);\s*'
            . '\$item = \$this->lumaSyncer->sync\(\$item\);/',
            $source,
        );

        $videoView = file_get_contents(
            dirname(__DIR__, 3)
            . '/src/Presentation/RequestHandlers/App/VideoView.php',
        );
        self::assertIsString($videoView);
        self::assertStringContainsString(
            'private LumaQueueItemSynchronizer $lumaSyncer',
            $videoView,
        );
        self::assertMatchesRegularExpression(
            '/\$video = \$this->falAiSyncer->sync\(\$video\);\s*'
            . '\$video = \$this->lumaSyncer->sync\(\$video\);/',
            $videoView,
        );
    }

    public function testPersistedLumaRequestParamsOmitTemporaryInputUrls(): void
    {
        $root = dirname(__DIR__, 3);
        $imageService = file_get_contents(
            $root . '/src/Ai/Infrastructure/Services/Luma/ImageService.php',
        );
        $videoService = file_get_contents(
            $root . '/src/Ai/Infrastructure/Services/Luma/VideoService.php',
        );

        self::assertIsString($imageService);
        self::assertIsString($videoService);
        self::assertStringContainsString(
            "unset(\$storedRequest['modify_image_ref']);",
            $imageService,
        );
        self::assertStringContainsString(
            "unset(\$storedParams['keyframes']);",
            $videoService,
        );
        self::assertStringContainsString(
            "'provider_input_object_keys'",
            $videoService,
        );
    }

    private function video(string $generationId): VideoEntity
    {
        $entity = $this->getMockBuilder(VideoEntity::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['hasMeta', 'getMeta', 'getState', 'getOutputFile'])
            ->getMock();
        $entity->method('hasMeta')->with('luma_id')->willReturn(true);
        $entity->method('getMeta')->willReturnCallback(
            static fn(string $key): mixed => match ($key) {
                'luma_id' => $generationId,
                'generation_stopped' => false,
                default => null,
            },
        );
        $entity->method('getState')->willReturn(State::QUEUED);
        $entity->method('getOutputFile')->willReturn(null);

        return $entity;
    }

    /** @template T of object
     * @param class-string<T> $class
     * @return T
     */
    private function withoutConstructor(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    private function uploadedPng(): UploadedFile
    {
        $image = imagecreatetruecolor(1, 1);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        $contents = ob_get_clean();
        imagedestroy($image);
        if (!is_string($contents)) {
            self::fail('Could not create a PNG fixture.');
        }

        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            'frame.png',
            'image/png',
        );
    }
}
