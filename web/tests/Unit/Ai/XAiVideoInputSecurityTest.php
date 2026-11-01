<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\Model;
use Ai\Infrastructure\Services\AbstractBaseService;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\xAi\Client;
use Ai\Infrastructure\Services\xAi\VideoService;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Presentation\Security\CanonicalPublicUrl;
use ReflectionClass;
use ReflectionProperty;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class XAiVideoInputSecurityTest extends TestCase
{
    public function testFrameIsValidatedInlineAndNeverPersistedAsPublicUrl(): void
    {
        $model = new Model('xai/grok-imagine-video');
        $api = $this->createMock(Client::class);
        $api
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                'POST',
                '/v1/videos/generations',
                self::callback(static function (array $body): bool {
                    $url = $body['image']['url'] ?? null;
                    return is_string($url)
                        && str_starts_with($url, 'data:image/png;base64,')
                        && !str_contains($url, 'cdn.avatawork');
                }),
            )
            ->willReturn($this->jsonResponse([
                'request_id' => 'request-safe-1',
            ]));
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn(new CreditCount(1));
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::once())->method('reserve');
        $billing->expects(self::never())->method('release');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');
        $service = $this->service($api, $calculator, $billing, $em, $model);

        $entity = $service->generateVideo(
            $this->createMock(WorkspaceEntity::class),
            $this->createMock(UserEntity::class),
            $model,
            [
                'prompt' => 'A safe prompt',
                'frames' => [$this->uploadedPng()],
            ],
        );

        self::assertSame(1, $entity->getMeta('input_image_count'));
        self::assertFalse(isset($entity->getRequestParams()->image_url));
        self::assertFalse(isset($entity->getRequestParams()->frames));
    }

    public function testOversizedFrameIsRejectedBeforeCreditReservation(): void
    {
        $model = new Model('xai/grok-imagine-video');
        $api = $this->createMock(Client::class);
        $api->expects(self::never())->method('sendRequest');
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->expects(self::never())->method('estimate');
        $billing = $this->createMock(BillingService::class);
        $billing->expects(self::never())->method('reserve');
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('flush');
        $oversized = new UploadedFile(
            (new StreamFactory())->createStream(self::pngBytes()),
            26 * 1024 * 1024,
            UPLOAD_ERR_OK,
            'frame.png',
            'image/png',
        );

        $this->expectException(ApiException::class);
        $this->service($api, $calculator, $billing, $em, $model)
            ->generateVideo(
                $this->createMock(WorkspaceEntity::class),
                $this->createMock(UserEntity::class),
                $model,
                ['prompt' => 'prompt', 'frames' => [$oversized]],
            );
    }

    public function testInvalidProviderResponseReleasesReservedCredit(): void
    {
        $model = new Model('xai/grok-imagine-video');
        $workspace = $this->createMock(WorkspaceEntity::class);
        $api = $this->createMock(Client::class);
        $api->method('sendRequest')->willReturn($this->jsonResponse([]));
        $estimate = new CreditCount(1);
        $calculator = $this->createMock(CostCalculator::class);
        $calculator->method('estimate')->willReturn($estimate);
        $billing = $this->createMock(BillingService::class);
        $billing
            ->expects(self::once())
            ->method('reserve')
            ->with($workspace, $estimate, $model);
        $billing
            ->expects(self::once())
            ->method('release')
            ->with($workspace, $estimate, $model);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::once())->method('flush');

        $this->expectException(DomainException::class);
        $this->service($api, $calculator, $billing, $em, $model)
            ->generateVideo(
                $workspace,
                $this->createMock(UserEntity::class),
                $model,
                ['prompt' => 'prompt'],
            );
    }

    private function service(
        Client $api,
        CostCalculator $calculator,
        BillingService $billing,
        EntityManagerInterface $em,
        Model $model,
    ): VideoService {
        $registry = (new ReflectionClass(ModelRegistry::class))
            ->newInstanceWithoutConstructor();
        $service = new VideoService(
            $api,
            $calculator,
            $registry,
            $billing,
            $em,
            new CanonicalPublicUrl('app.avatawork.test', true),
            'xai-webhook-secret',
            true,
        );
        $models = new ReflectionProperty(AbstractBaseService::class, 'models');
        $models->setAccessible(true);
        $models->setValue($service, [$model->value => []]);

        return $service;
    }

    private function jsonResponse(array $payload): Response
    {
        $response = (new Response())->withHeader(
            'Content-Type',
            'application/json',
        );
        $response->getBody()->write(json_encode(
            $payload,
            JSON_THROW_ON_ERROR,
        ));
        $response->getBody()->rewind();

        return $response;
    }

    private function uploadedPng(): UploadedFile
    {
        return new UploadedFile(
            (new StreamFactory())->createStream(self::pngBytes()),
            strlen(self::pngBytes()),
            UPLOAD_ERR_OK,
            'frame.png',
            'image/png',
        );
    }

    private static function pngBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
            true,
        );
    }
}
