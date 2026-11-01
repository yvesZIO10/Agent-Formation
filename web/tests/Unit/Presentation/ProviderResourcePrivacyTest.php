<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Ai\Domain\ValueObjects\Meta;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\ValueObjects\Model;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\LibraryItemMetaResourceFilter;
use Presentation\Resources\Api\VideoResource;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

final class ProviderResourcePrivacyTest extends TestCase
{
    public function testInternalProviderIdentifiersAndControlUrlsAreNotPublic(): void
    {
        $public = LibraryItemMetaResourceFilter::publicMeta(new Meta([
            'falai_id' => 'request-secret',
            'falai_response_url' => 'https://queue.fal.run/result/request-secret',
            'provider_response_url' => 'https://queue.fal.run/result/provider-secret',
            'provider_output_url' => 'https://cdn.example/provider-output-secret',
            'falai_output_url' => 'https://fal.media/provider-output-secret',
            'future_response_url' => 'https://queue.fal.run/result/future-secret',
            'future_request_id' => 'future-request-secret',
            'vendor_generation_id' => 'future-generation-secret',
            'provider_job_id' => 'provider-job-secret',
            'falai_status_url' => 'https://queue.fal.run/status/request-secret',
            'falai_cancel_url' => 'https://queue.fal.run/cancel/request-secret',
            'falai_webhook_digests' => ['internal-replay-digest'],
            'luma_id' => 'generation-secret',
            'provider_request_id' => 'provider-secret',
            'request_id' => 'generic-secret',
            'gateway_request_id' => 'gateway-secret',
            'failure_reason' => 'safe public message',
        ]))->jsonSerialize();

        self::assertSame(['failure_reason' => 'safe public message'], $public);
    }

    public function testImageAndVideoResourcesApplyTheFilter(): void
    {
        $user = new UserEntity(
            new Email('provider-resource@example.test'),
            new FirstName('Provider'),
            new LastName('Resource'),
        );
        $workspace = $user->getCurrentWorkspace();

        $entities = [
            new ImageEntity(
                $workspace,
                $user,
                new Model('provider/image'),
            ),
            new VideoEntity(
                $workspace,
                $user,
                new Model('provider/video'),
            ),
        ];

        foreach ($entities as $entity) {
            $entity->addMeta('falai_id', 'request-secret');
            $entity->addMeta(
                'falai_response_url',
                'https://queue.fal.run/result/request-secret',
            );
            $entity->addMeta('caption', 'safe');

            $resource = $entity instanceof ImageEntity
                ? new ImageResource($entity)
                : new VideoResource($entity);
            $payload = $resource->jsonSerialize();
            self::assertSame(
                ['caption' => 'safe'],
                $payload['meta']->jsonSerialize(),
            );
        }
    }

    public function testVisualStudioNeverRoundTripsProviderCapabilityUrls(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3) . '/resources/assets/js/app/visual-studio.jsx',
        );
        self::assertIsString($source);
        self::assertStringContainsString('frame_library_item_ids[]', $source);
        self::assertStringNotContainsString('frame_response_urls[]', $source);
        self::assertStringNotContainsString('providerResponseUrl', $source);
        self::assertStringNotContainsString('falai_response_url', $source);
        self::assertStringNotContainsString("body.append('frame_urls[]'", $source);
    }
}
