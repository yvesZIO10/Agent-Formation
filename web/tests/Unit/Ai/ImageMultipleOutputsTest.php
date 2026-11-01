<?php

declare(strict_types=1);
namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\Exceptions\DomainException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\RequestParams;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client;
use Ai\Infrastructure\Services\FalAi\ImageGeneratorService;
use Ai\Infrastructure\Services\FalAi\ImageWebhookProcessor;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ImageMultipleOutputsTest extends TestCase
{
    private function payload(): object
    {
        // Use GD to produce a known-valid PNG on every supported runtime.
        $image = imagecreatetruecolor(1, 1);
        ob_start(); imagepng($image); $bytes = ob_get_clean(); imagedestroy($image);
        $url = 'data:image/png;base64,' . base64_encode($bytes);
        return (object) ['status' => 'COMPLETED', 'billable_units' => 3,
            'payload' => (object) ['images' => array_fill(0, 3, (object) ['url' => $url])]];
    }

    private function setupProcessor(int $writes = 3): array
    {
        $workspace = $this->createMock(WorkspaceEntity::class);
        $entity = new ImageEntity($workspace, $this->createMock(UserEntity::class), new Model('test-images'), RequestParams::fromArray(['num_images' => 3]));
        $entity->setState(State::QUEUED);
        $cdn = $this->createMock(CdnInterface::class);
        $n = 0;
        $cdn->method('generatePath')->willReturnCallback(static function () use (&$n): string { return 'outputs/' . ++$n . '.png'; });
        $cdn->expects(self::exactly($writes))->method('write');
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('getUrl')->willReturnCallback(static fn ($path) => 'https://cdn.test/' . $path);
        $calc = $this->createMock(CostCalculator::class);
        $client = $this->createMock(Client::class);
        $client->expects(self::never())->method('sendQueueRequest');
        $processor = new ImageWebhookProcessor($client, (new \ReflectionClass(ProviderMediaFetcher::class))->newInstanceWithoutConstructor(), $cdn, $calc, $this->createMock(EventDispatcherInterface::class));
        return [$processor, $entity, $cdn, $calc, $workspace];
    }

    public function testAllOutputsAreKeptInOrderAndRepeatedCompletionIsNotBilledTwice(): void
    {
        [$processor, $entity, , $calc, $workspace] = $this->setupProcessor();
        $entity->addMeta('falai_response_url', 'https://queue.fal.run/result');
        $entity->addMeta('reserved_credit', 6);
        $calc->expects(self::once())->method('calculate')->with(3, $entity->getModel(), null, ['num_images' => 3])->willReturn(new CreditCount(6));
        $workspace->expects(self::once())->method('unallocate')->with(new CreditCount(6));
        $workspace->expects(self::once())->method('deductCredit')->with(new CreditCount(6), false);
        $processor($entity, $this->payload());
        $processor($entity, $this->payload());
        self::assertCount(3, $entity->getOutputFiles());
        self::assertSame($entity->getOutputFiles()[0], $entity->getOutputFile());
        self::assertSame([0, 1, 2], array_map(static fn ($file) => $file->getMeta('output_index'), $entity->getOutputFiles()));
        self::assertCount(3, iterator_to_array($entity->getFiles()));
        self::assertTrue($entity->getState()->isSuccess());
    }

    public function testInvalidLaterOutputDoesNotPublishPartialResultsAndCleansStagedFiles(): void
    {
        [$processor, $entity, $cdn] = $this->setupProcessor(1);
        $payload = $this->payload();
        $payload->payload->images[1] = (object) ['url' => 'invalid-url'];
        $cdn->expects(self::once())->method('delete')->with('outputs/1.png');
        try {
            $processor($entity, $payload);
            self::fail('Invalid output must fail validation');
        } catch (ApiException) {
            self::assertNull($entity->getOutputFile());
            self::assertSame([], $entity->getOutputFiles());
        }
    }

    public function testReservationScalesWithEverySupportedImageCountKeyButFinalBillingDoesNotMultiplyAgain(): void
    {
        foreach (['num_images', 'num_results', 'num_samples'] as $key) {
            $registry = $this->createMock(ModelRegistry::class);
            $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [[
                'key' => 'test-images', 'type' => 'image', 'config' => ['params' => [['key' => $key, 'min' => 1, 'max' => 4]]],
            ]]]]);
            $calc = new CostCalculator($registry, ['test-images' => 2]);
            self::assertEquals(6, $calc->estimate('test-images', params: [$key => 3])->value);
            self::assertEquals(6, $calc->calculate(3, 'test-images', params: [$key => 3])->value);
        }
    }

    public function testSuccessfulOutputsAreBillingEvidenceWhenFalReportsZeroUnits(): void
    {
        [$processor, $entity, , $calc, $workspace] = $this->setupProcessor();
        $entity->addMeta('falai_response_url', 'https://queue.fal.run/result');
        $entity->addMeta('reserved_credit', 6);
        $payload = $this->payload();
        $payload->billable_units = 0;
        $calc->expects(self::once())->method('calculate')->with(3, $entity->getModel(), null, ['num_images' => 3])->willReturn(new CreditCount(6));
        $workspace->expects(self::once())->method('unallocate')->with(new CreditCount(6));
        $workspace->expects(self::once())->method('deductCredit')->with(new CreditCount(6), false);
        $processor($entity, $payload);
        self::assertSame(3, $entity->getMeta('falai_billable_units'));
    }

    public function testAnImageRateBillsTheImagesMadeAndAMegapixelRateFalsOwnUnits(): void
    {
        // 01/10 : Ideogram compte en centimes (2,5 unités pour une image Quality), Krea en dixièmes de centime ;
        // multipliées par un tarif à l'image, ces unités facturaient deux images, ou soixante.
        foreach ([['image', 7.5, 3], ['megapixels', 3.6, 3.6]] as [$unit, $units, $billed]) {
            [$processor, $entity, , $calc, $workspace] = $this->setupProcessor();
            $entity->addMeta('falai_response_url', 'https://queue.fal.run/result');
            $entity->addMeta('reserved_credit', 6);
            $payload = $this->payload();
            $payload->billable_units = $units;
            $calc->method('unitOf')->willReturn($unit);
            $calc->expects(self::once())->method('calculate')->with($billed, $entity->getModel(), null, ['num_images' => 3])->willReturn(new CreditCount(6));
            $processor($entity, $payload);
            self::assertEquals($billed, $entity->getMeta('falai_billable_units'), $unit);
        }
    }

    /** @dataProvider invalidCounts */
    public function testInvalidCountIsRejectedBeforeSubmission(mixed $count): void
    {
        $service = (new \ReflectionClass(ImageGeneratorService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'normalizeParamValue');
        $method->setAccessible(true);
        $this->expectException(DomainException::class);
        $method->invoke($service, $count, ['key' => 'num_images', 'type' => 'integer', 'min' => 1, 'max' => 4]);
    }
    public static function invalidCounts(): array { return [[0], [5], ['1.5'], ['abc'], [-1]]; }
}
