<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\GenerationFailureClassifier;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\InsufficientCreditsException;
use Ai\Domain\Exceptions\ModelNotAccessibleException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Parts\ErrorPart as PersistedErrorPart;
use Ai\Domain\ValueObjects\Stream\ErrorPart;
use Billing\Domain\Exceptions\UsageLimitException;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Doctrine\DBAL\Query;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

final class GenerationFailureClassifierTest extends TestCase
{
    public function testMissingSchemaColumnIsBlamedOnThePlatformNotTheModel(): void
    {
        // The failure that started this: every paid model returned the same
        // generic sentence while an unapplied migration was the only cause.
        $failure = (new GenerationFailureClassifier())->classify(
            $this->missingColumnException(),
            'run-1'
        );

        self::assertSame('platform_error', $failure->code);
        self::assertStringContainsString('Internal Avatawork error', $failure->message);
        self::assertStringContainsString('the model isn’t at fault', $failure->message);
        self::assertTrue($failure->retryable);
        self::assertSame('run-1', $failure->reference);
    }

    public function testProviderRefusalIsSeparatedFromAPlatformFault(): void
    {
        $failure = (new GenerationFailureClassifier())->classify(
            new ApiException('deepseek/deepseek-v4-pro is temporarily rate-limited upstream.')
        );

        self::assertSame('provider_error', $failure->code);
        self::assertTrue($failure->retryable);
    }

    public function testProviderTextNeverBecomesTheUserFacingMessage(): void
    {
        // Provider payloads carry routing and account detail; AiProviderException
        // already settled that they stay server-side.
        $failure = (new GenerationFailureClassifier())->classify(
            new ApiException('sk-or-v1-secret rejected for workspace 019f50c7')
        );

        self::assertStringNotContainsString('sk-or-v1-secret', $failure->message);
        self::assertStringNotContainsString('019f50c7', $failure->message);
    }

    public function testAProviderAccountWithoutCreditIsNotOfferedForRetry(): void
    {
        // 22/09 : OpenAI « insufficient_quota » s'affichait comme un refus à réessayer.
        $failure = (new GenerationFailureClassifier())->classify(
            new \Ai\Domain\Exceptions\ProviderQuotaExhaustedException('no credits')
        );

        self::assertSame('provider_quota_exhausted', $failure->code);
        self::assertFalse($failure->retryable);
    }

    public function testUnreachableProviderIsDistinctFromARefusedRequest(): void
    {
        $failure = (new GenerationFailureClassifier())->classify(
            $this->networkException()
        );

        self::assertSame('provider_unreachable', $failure->code);
        self::assertTrue($failure->retryable);
    }

    public function testBillingAndModelAccessAreNotOfferedForRetry(): void
    {
        $classifier = new GenerationFailureClassifier();

        $credits = $classifier->classify(new InsufficientCreditsException());
        self::assertSame('billing_rejected', $credits->code);
        self::assertFalse($credits->retryable);

        $limit = $classifier->classify(new UsageLimitException());
        self::assertSame('billing_rejected', $limit->code);
        self::assertFalse($limit->retryable);

        $model = $classifier->classify(
            new ModelNotAccessibleException(new Model('openrouter/deepseek/deepseek-v4-pro'))
        );
        self::assertSame('model_unavailable', $model->code);
        self::assertFalse($model->retryable);
    }

    public function testACauseWrappedByAGenericExceptionStillDecidesTheCategory(): void
    {
        // Repositories and services routinely rewrap; the outermost frame is
        // the least specific one, so it must not win.
        $wrapped = new RuntimeException(
            'Unable to persist the assistant message.',
            0,
            new RuntimeException('flush failed', 0, $this->missingColumnException())
        );

        self::assertSame(
            'platform_error',
            (new GenerationFailureClassifier())->classify($wrapped)->code
        );
    }

    public function testBillingOutranksAnInfrastructureCauseInTheSameChain(): void
    {
        $failure = (new GenerationFailureClassifier())->classify(
            new InsufficientCreditsException(
                'Insufficient credits.',
                0,
                $this->missingColumnException()
            )
        );

        self::assertSame('billing_rejected', $failure->code);
    }

    public function testAnUnrecognisedFailureKeepsTheGenericMessage(): void
    {
        $failure = (new GenerationFailureClassifier())->classify(
            new RuntimeException('provider-secret')
        );

        self::assertSame('generation_failed', $failure->code);
        self::assertSame('Generation failed. Please try again.', $failure->message);
        self::assertStringNotContainsString('provider-secret', $failure->message);
    }

    public function testStreamPartPublishesTheCategoryWhereTheBrowserReadsIt(): void
    {
        $failure = (new GenerationFailureClassifier())->classify(
            $this->missingColumnException(),
            'run-42'
        );

        $payload = (new ErrorPart(
            $failure->message,
            $failure->code,
            $failure->retryable,
            $failure->reference,
        ))->jsonSerialize();

        self::assertSame('error', $payload['type']);
        self::assertSame('platform_error', $payload['code']);
        self::assertTrue($payload['retryable']);
        self::assertSame('run-42', $payload['reference']);
        self::assertSame([], $payload['attributes']);
    }

    public function testAPlainStreamErrorStillSerializesWithoutTheNewFields(): void
    {
        $payload = (new ErrorPart('Quelque chose a cassé.'))->jsonSerialize();

        self::assertSame(
            ['type' => 'error', 'message' => 'Quelque chose a cassé.', 'attributes' => []],
            $payload
        );
    }

    public function testPersistedErrorPartRoundTripsTheCategory(): void
    {
        $part = new PersistedErrorPart('Panne interne.', 'platform_error', 'run-7');
        $restored = PersistedErrorPart::fromArray($part->toArray());

        self::assertSame('platform_error', $restored->code);
        self::assertSame('run-7', $restored->reference);
    }

    public function testPersistedErrorPartStillReadsRowsWrittenBeforeTheCategoryExisted(): void
    {
        $restored = PersistedErrorPart::fromArray([
            'type' => 'error',
            'message' => 'La génération a échoué. Veuillez réessayer.',
        ]);

        self::assertNull($restored->code);
        self::assertNull($restored->reference);
        self::assertSame(
            ['type' => 'error', 'message' => 'La génération a échoué. Veuillez réessayer.'],
            $restored->toArray()
        );
    }

    /** Rebuilt from the exception chain the incident actually logged. */
    private function missingColumnException(): InvalidFieldNameException
    {
        return new InvalidFieldNameException(
            PdoDriverException::new(new PDOException(
                "SQLSTATE[42S22]: Column not found: 1054 Unknown column"
                . " 'expiry_policy' in 'field list'"
            )),
            new Query('INSERT INTO credit_reservation', [], [])
        );
    }

    private function networkException(): NetworkExceptionInterface
    {
        return new class ('openrouter.ai timed out') extends RuntimeException implements
            NetworkExceptionInterface {
            public function getRequest(): RequestInterface
            {
                throw new RuntimeException('Not needed for this test.');
            }
        };
    }
}
