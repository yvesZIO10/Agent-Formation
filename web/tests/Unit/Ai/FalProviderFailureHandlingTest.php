<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client;
use Ai\Infrastructure\Services\FalAi\VideoWebhookProcessor;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Billing\Domain\Services\BillingService;
use Billing\Domain\ValueObjects\CreditCount;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use Psr\Http\Client\ClientInterface;
use ReflectionClass;
use Shared\Infrastructure\FileSystem\CdnInterface;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class FalProviderFailureHandlingTest extends TestCase
{
    public function testClientReturnsPermanentContentPolicyResult(): void
    {
        $response = new JsonResponse([
            'detail' => [[
                'loc' => ['body', 'prompt'],
                'msg' => 'The content could not be processed because it contained '
                    . 'material flagged by a content checker.',
                'type' => 'content_policy_violation',
            ]],
        ], 422, ['X-Fal-Retryable' => 'false']);
        $http = $this->createMock(ClientInterface::class);
        $http->expects(self::once())->method('sendRequest')->willReturn($response);
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            'fal-key',
        );

        $result = $client->readQueueResult(
            'https://queue.fal.run/fal-ai/test/requests/request-1/response',
        );

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame('ERROR', $result->status);
        self::assertSame('content_policy_violation', $result->error_type);
        self::assertStringContainsString(
            'safety check',
            $result->error,
        );
    }

    public function testClientKeepsTemporaryMissingResultRetryable(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http
            ->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new JsonResponse([
                'detail' => 'Request not found',
            ], 404));
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            'fal-key',
        );

        $result = $client->readQueueResult(
            'https://queue.fal.run/fal-ai/test/requests/request-1/response',
        );

        self::assertNull($result);
    }

    public function testClientTreatsCompletedResultInternalErrorAsTerminal(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http
            ->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new JsonResponse([
                'detail' => 'Internal Server Error',
            ], 500));
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            'fal-key',
        );

        $result = $client->readQueueResult(
            'https://queue.fal.run/fal-ai/test/requests/request-1/response',
        );

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame('ERROR', $result->status);
        self::assertSame('Internal Server Error', $result->error);
    }

    public function testClientKeepsGatewayFailureRetryable(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http
            ->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new JsonResponse([
                'detail' => 'Service Unavailable',
            ], 503));
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            'fal-key',
        );

        $result = $client->readQueueResult(
            'https://queue.fal.run/fal-ai/test/requests/request-1/response',
        );

        self::assertNull($result);
    }

    public function testClientHonorsExplicitRetryHintOnInternalError(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http
            ->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new JsonResponse(
                ['detail' => 'Internal Server Error'],
                500,
                ['X-Fal-Retryable' => 'true'],
            ));
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            'fal-key',
        );

        $result = $client->readQueueResult(
            'https://queue.fal.run/fal-ai/test/requests/request-1/response',
        );

        self::assertNull($result);
    }

    public function testClientCarriesBillableUnitsWithSuccessfulQueueResult(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http
            ->expects(self::once())
            ->method('sendRequest')
            ->willReturn(new JsonResponse(
                ['images' => [['url' => 'https://fal.media/output.png']]],
                200,
                ['X-Fal-Billable-Units' => '3'],
            ));
        $client = new Client(
            $http,
            new RequestFactory(),
            new StreamFactory(),
            'fal-key',
        );

        $result = $client->readQueueResult(
            'https://queue.fal.run/fal-ai/test/requests/request-1/response',
        );

        self::assertInstanceOf(\stdClass::class, $result);
        self::assertSame('OK', $result->status);
        self::assertSame(3.0, $result->billable_units);
        self::assertSame(
            'https://fal.media/output.png',
            $result->payload->images[0]->url,
        );
    }

    public function testVideoFailureReleasesReservedCreditsAndStoresSafeReason(): void
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);
        $model = new Model('fal-ai/veo3.1/fast');
        $video = new VideoEntity($workspace, $user, $model);
        $video->setState(State::PROCESSING);
        $video->addMeta('reserved_credit', 1320);

        $billing = $this->createMock(BillingService::class);
        $billing
            ->expects(self::once())
            ->method('release')
            ->with(
                $workspace,
                self::callback(
                    static fn(CreditCount $credit): bool =>
                        (float) $credit->value === 1320.0,
                ),
                $model,
            );

        $processor = new VideoWebhookProcessor(
            $this->clientWithoutNetwork(),
            (new ReflectionClass(ProviderMediaFetcher::class))
                ->newInstanceWithoutConstructor(),
            $this->createMock(CdnInterface::class),
            $this->createMock(CostCalculator::class),
            $billing,
        );

        $processor($video, (object) [
            'status' => 'ERROR',
            'error_type' => 'content_policy_violation',
            'payload' => (object) [
                'detail' => [(object) [
                    'type' => 'content_policy_violation',
                    'msg' => 'The content was flagged by a content checker.',
                ]],
            ],
        ]);

        self::assertSame(State::FAILED, $video->getState());
        self::assertSame(
            'content_policy_violation',
            $video->getMeta('provider_error_type'),
        );
        self::assertStringContainsString(
            'safety check',
            (string) $video->getMeta('failure_reason'),
        );
        self::assertSame(0.0, (float) $video->getCost()->value);
    }

    public function testAnEmptyFalAccountIsTheQuotaErrorAndNeverNamesTheProvider(): void
    {
        // t23 : réponse réelle du 28/09, pendant le banc vidéo.
        $http = $this->createMock(ClientInterface::class);
        $http->method('sendRequest')->willReturn(new JsonResponse(
            ['detail' => 'User is locked. Reason: Exhausted balance. Top up your balance at fal.ai/dashboard/billing.'],
            403,
        ));
        $client = new Client($http, new RequestFactory(), new StreamFactory(), 'fal-key');

        try {
            $client->sendRequest('POST', 'fal-ai/lyria2', ['prompt' => 'x']);
            self::fail('An empty account must throw.');
        } catch (\Ai\Domain\Exceptions\ProviderQuotaExhaustedException $error) {
            self::assertStringNotContainsStringIgnoringCase('fal', $error->getMessage());
        }
    }

    private function clientWithoutNetwork(): Client
    {
        return new Client(
            $this->createMock(ClientInterface::class),
            new RequestFactory(),
            new StreamFactory(),
            'fal-key',
        );
    }
}
