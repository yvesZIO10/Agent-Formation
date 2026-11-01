<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\StreamPartAssembler;
use Ai\Domain\ValueObjects\Parts\ErrorPart;
use Ai\Domain\ValueObjects\Parts\PartCollection;
use Ai\Domain\ValueObjects\Stream\ErrorPart as StreamedError;
use PHPUnit\Framework\TestCase;

/**
 * A failed answer offers "try again" only when the failure says it is worth
 * trying. The streamed failure carries that flag; the stored one dropped it,
 * so reopening the conversation turned every failure into a dead end.
 */
class ErrorPartRetryabilityTest extends TestCase
{
    public function testStoredErrorKeepsTheRetryFlagAcrossAReload(): void
    {
        $part = new ErrorPart(
            'La génération a échoué.',
            'provider_unavailable',
            'run-42',
            true
        );

        $data = $part->toArray();
        $this->assertTrue($data['retryable']);

        $reloaded = ErrorPart::fromArray($data);
        $this->assertTrue($reloaded->retryable);
        $this->assertSame('provider_unavailable', $reloaded->code);
        $this->assertSame('run-42', $reloaded->reference);
    }

    public function testAnErrorWithoutTheFlagStaysUndecided(): void
    {
        $reloaded = ErrorPart::fromArray([
            'type' => 'error',
            'message' => 'Ancienne erreur enregistrée avant le drapeau.',
        ]);

        $this->assertNull($reloaded->retryable);
        $this->assertArrayNotHasKey('retryable', $reloaded->toArray());
    }

    public function testTheAssemblerCarriesTheFlagFromTheStreamToTheStoredPart(): void
    {
        $parts = (new StreamPartAssembler())->fold(
            new PartCollection(),
            new StreamedError(
                'La réponse a été interrompue avant sa fin.',
                'generation_cancelled',
                true,
                'run-42'
            )
        );

        $stored = $parts->last();
        $this->assertInstanceOf(ErrorPart::class, $stored);
        $this->assertTrue($stored->retryable);
        $this->assertSame('run-42', $stored->reference);
    }
}
