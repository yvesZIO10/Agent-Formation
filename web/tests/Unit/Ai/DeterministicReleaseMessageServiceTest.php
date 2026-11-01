<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\Stream\TextDeltaPart;
use Ai\Infrastructure\Services\DeterministicReleaseMessageService;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;

final class DeterministicReleaseMessageServiceTest extends TestCase
{
    /**
     * Deux modèles nommés, et aucun autre : celui de la recette, et la capacité
     * que le banc ajoute à son registre en tête du catalogue de chat — sans quoi
     * une demande envoyée depuis l'écran tombait sur un fournisseur absent.
     */
    public function testItOnlySupportsTheTwoModelsTheBankDeclares(): void
    {
        $service = new DeterministicReleaseMessageService();

        self::assertTrue($service->supportsModel(
            new Model(DeterministicReleaseMessageService::MODEL),
        ));
        self::assertTrue($service->supportsModel(
            new Model(DeterministicReleaseMessageService::AGENT_MODEL),
        ));
        self::assertFalse($service->supportsModel(new Model('openai/gpt-4o')));
        self::assertSame(
            [
                DeterministicReleaseMessageService::MODEL,
                DeterministicReleaseMessageService::AGENT_MODEL,
            ],
            array_map(
                static fn(Model $model): ?string => $model->value,
                iterator_to_array($service->getSupportedModels(), false),
            ),
        );
    }

    public function testItReturnsAZeroCostDeterministicStream(): void
    {
        $service = new DeterministicReleaseMessageService();
        $stream = $service->generateMessage(
            new Model(DeterministicReleaseMessageService::MODEL),
            $this->createMock(MessageEntity::class),
        );

        $parts = iterator_to_array($stream, false);

        self::assertCount(1, $parts);
        self::assertInstanceOf(TextDeltaPart::class, $parts[0]);
        self::assertSame('Release E2E assistant response.', $parts[0]->delta);
        self::assertInstanceOf(CreditCount::class, $stream->getReturn());
        self::assertSame('0', $stream->getReturn()->value);
    }
}
