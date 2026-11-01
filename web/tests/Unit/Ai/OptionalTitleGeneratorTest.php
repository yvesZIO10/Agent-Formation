<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Application\Services\OptionalTitleGenerator;
use Ai\Application\Services\Titler;
use Ai\Domain\Completion\TextCompletionResponse;
use Ai\Domain\Completion\TextCompletionServiceInterface;
use Ai\Domain\Services\AiServiceFactoryInterface;
use Ai\Domain\ValueObjects\Content;
use Ai\Domain\ValueObjects\Model;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\Support\Fixtures;

/**
 * Every generation handler titled its result between producing it and saving
 * it, with nothing catching a failure.
 *
 * A developer whose machine could not reach the titler saw it directly: the
 * image was generated and paid for at the provider, the title call failed on
 * the next line, and the line that persists the entity was never reached. The
 * request returned 500 and the image was gone.
 */
final class OptionalTitleGeneratorTest extends TestCase
{
    public function testAFailingTitlerYieldsNoTitleRatherThanAnException(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        $result = $this->generator($this->throwingFactory())
            ->generate($workspace, new Content('a red bicycle'));

        self::assertNull($result);
    }

    public function testAFailureIsRecordedSoItIsNotSilent(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $logged = [];

        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(
            function (string $message, array $context = []) use (&$logged): void {
                $logged[] = [$message, $context];
            },
        );

        $this->generator($this->throwingFactory(), $logger)
            ->generate($workspace, new Content('a red bicycle'));

        self::assertCount(1, $logged);
        self::assertSame('Generated item title could not be produced.', $logged[0][0]);
        self::assertArrayHasKey('exception', $logged[0][1]);
        self::assertSame(
            (string) $workspace->getId(),
            $logged[0][1]['workspace_id'],
        );
    }

    public function testASuccessfulTitleIsReturnedUntouched(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();

        $service = $this->createMock(TextCompletionServiceInterface::class);
        $service->method('complete')->willReturn(
            new TextCompletionResponse('A red bicycle', new CreditCount(3)),
        );

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        $result = $this->generator($factory)
            ->generate($workspace, new Content('a red bicycle'));

        self::assertNotNull($result);
        self::assertSame('A red bicycle', $result->title->value);
        self::assertSame(3.0, (float) $result->cost->value);
    }

    public function testTheTitlerIsAskedForWithTheConfiguredModel(): void
    {
        // Portia 5: the titler model is one installation-wide option
        // (option.features.titler.model), no longer a per-plan setting.
        [, $workspace] = Fixtures::userAndWorkspace();

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->expects(self::once())
            ->method('create')
            ->with(
                TextCompletionServiceInterface::class,
                self::callback(static fn(Model $m): bool => $m->value === 'gpt-4.1-mini'),
            )
            ->willThrowException(new RuntimeException('stop here'));

        self::assertNull(
            (new OptionalTitleGenerator(new Titler($factory, 'gpt-4.1-mini')))
                ->generate($workspace, new Content('a red bicycle')),
        );
    }

    public function testAFactoryThatCannotResolveATitlerIsAlsoAbsorbed(): void
    {
        // The failure can precede the provider call: an unknown or disabled
        // titler model throws inside create(), not complete().
        [, $workspace] = Fixtures::userAndWorkspace();

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willThrowException(
            new RuntimeException('No title service for this model.'),
        );

        self::assertNull(
            $this->generator($factory)->generate($workspace, new Content('x')),
        );
    }

    private function generator(
        AiServiceFactoryInterface $factory,
        ?LoggerInterface $logger = null,
    ): OptionalTitleGenerator {
        return new OptionalTitleGenerator(new Titler($factory), $logger);
    }

    private function throwingFactory(): AiServiceFactoryInterface
    {
        $service = $this->createMock(TextCompletionServiceInterface::class);
        $service->method('complete')->willThrowException(
            // What the developer's machine actually produced.
            new RuntimeException(
                'Failed to connect to openrouter.ai port 443 after 212 ms',
            ),
        );

        $factory = $this->createMock(AiServiceFactoryInterface::class);
        $factory->method('create')->willReturn($service);

        return $factory;
    }
}
