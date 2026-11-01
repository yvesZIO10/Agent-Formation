<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Exceptions\ApiException;
use Ai\Domain\ValueObjects\Model;
use Ai\Domain\ValueObjects\State;
use Ai\Infrastructure\Services\CostCalculator;
use Ai\Infrastructure\Services\FalAi\Client as FalAiClient;
use Ai\Infrastructure\Services\FalAi\CompositionService as FalAiCompositionService;
use Ai\Infrastructure\Services\FalAi\Helper;
use Ai\Infrastructure\Services\FalAi\ImageGeneratorService;
use Ai\Infrastructure\Services\FalAi\ImageWebhookProcessor;
use Ai\Infrastructure\Services\FalAi\KlingVoiceService;
use Ai\Infrastructure\Services\FalAi\VideoService;
use Ai\Infrastructure\Services\ProviderNetwork\ProviderMediaFetcher;
use Ai\Infrastructure\Services\WebResearch\DnsResolverInterface;
use Ai\Infrastructure\Services\WebResearch\PublicHttpFetcher;
use Ai\Infrastructure\Services\WebResearch\WebResearchUrlGuard;
use Billing\Domain\ValueObjects\CreditCount;
use Doctrine\ORM\EntityManagerInterface;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use ReflectionMethod;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class FalAiPayloadBuilderTest extends TestCase
{
    public function testRegistryFilesHaveUniqueModelKeysAndValidProductContracts(): void
    {
        $allowedStudios = ['image', 'video', 'audio', 'visual'];
        $allowedWorkflows = [
            'image.create',
            'image.edit',
            'image.pattern',
            'image.vector',
            'image.upscale',
            'image.remove-background',
            'image.remove-object',
            'image.product-shot',
            'image.face-enhance',
            'image.virtual-tryon',
            'audio.music',
            'audio.sound-effect',
            'video.create',
            'video.reference',
            'video.edit',
            'video.motion',
            'video.upscale',
            'video.lipsync',
            'video.swap',
            'video.sound-effects',
        ];

        foreach (['base.json'] as $file) {
            $registry = $this->registryData($file);
            $keys = [];
            $productizedCount = 0;

            self::assertIsArray($registry['directory'] ?? null, sprintf('%s must define a directory.', $file));

            foreach ($registry['directory'] as $service) {
                foreach ($service['models'] ?? [] as $model) {
                    $key = (string) ($model['key'] ?? '');
                    self::assertNotSame('', $key, sprintf('Every model in %s needs a key.', $file));
                    self::assertArrayNotHasKey($key, $keys, sprintf('Duplicate model key %s in %s.', $key, $file));
                    $keys[$key] = true;

                    $product = $model['config']['product'] ?? null;
                    if ($product === null) {
                        continue;
                    }

                    $productizedCount++;
                    self::assertNotEmpty($product['family'] ?? null, sprintf('%s needs product.family.', $key));
                    self::assertIsArray($product['studios'] ?? null, sprintf('%s needs product.studios.', $key));
                    self::assertIsArray($product['workflows'] ?? null, sprintf('%s needs product.workflows.', $key));
                    self::assertNotEmpty($product['studios'], sprintf('%s needs at least one product studio.', $key));
                    self::assertNotEmpty($product['workflows'], sprintf('%s needs at least one product workflow.', $key));

                    foreach ($product['studios'] as $studio) {
                        self::assertContains($studio, $allowedStudios, sprintf('%s has unknown product studio %s.', $key, $studio));
                    }

                    foreach ($product['workflows'] as $workflow) {
                        self::assertContains($workflow, $allowedWorkflows, sprintf('%s has unknown product workflow %s.', $key, $workflow));
                    }

                    if (in_array($model['type'] ?? null, ['image', 'video'], true)) {
                        self::assertContains($model['type'], $product['studios'], sprintf('%s must include its native studio.', $key));
                    }

                    if (($model['type'] ?? null) === 'composition') {
                        self::assertContains('audio', $product['studios'], sprintf('%s must include the audio studio.', $key));
                    }

                    foreach (['features', 'required_inputs', 'optional_inputs', 'badges'] as $listKey) {
                        if (array_key_exists($listKey, $product)) {
                            self::assertIsArray($product[$listKey], sprintf('%s product.%s must be an array.', $key, $listKey));
                        }
                    }

                    if (array_key_exists('rank', $product)) {
                        self::assertIsNumeric($product['rank'], sprintf('%s product.rank must be numeric.', $key));
                    }
                }
            }

            self::assertGreaterThan(0, $productizedCount, sprintf('%s should contain productized models.', $file));
        }
    }

    public function testFalAiComplexParameterContractsAreValid(): void
    {
        $jsonTypes = ['json', 'array', 'object', 'list'];

        foreach (['base.json'] as $file) {
            foreach ($this->falAiModelsByKey($file) as $modelKey => $model) {
                $config = $model['config'] ?? [];
                $fieldKeys = [];

                foreach ([...($config['params'] ?? []), ...($config['json_params'] ?? [])] as $param) {
                    $key = (string) ($param['key'] ?? '');
                    self::assertNotSame('', $key, sprintf('%s has a parameter without key in %s.', $modelKey, $file));
                    self::assertArrayNotHasKey($key, $fieldKeys, sprintf('%s repeats parameter key %s in %s.', $modelKey, $key, $file));
                    $fieldKeys[$key] = true;

                    foreach ($param['options'] ?? [] as $option) {
                        self::assertArrayHasKey('value', $option, sprintf('%s.%s has an option without value.', $modelKey, $key));
                        self::assertNotSame('', (string) ($option['label'] ?? ''), sprintf('%s.%s has an option without label.', $modelKey, $key));
                    }
                }

                foreach ($config['json_params'] ?? [] as $param) {
                    $key = (string) $param['key'];
                    self::assertContains($param['type'] ?? null, $jsonTypes, sprintf('%s.%s must declare a JSON-compatible type.', $modelKey, $key));

                    $placeholder = $param['placeholder'] ?? null;
                    if (is_string($placeholder) && trim($placeholder) !== '') {
                        json_decode($placeholder, true);
                        self::assertSame(JSON_ERROR_NONE, json_last_error(), sprintf('%s.%s has an invalid JSON placeholder.', $modelKey, $key));
                    }
                }

                foreach ($config['media_inputs'] ?? [] as $input) {
                    $key = (string) ($input['key'] ?? '');
                    self::assertNotSame('', $key, sprintf('%s has a media input without key in %s.', $modelKey, $file));
                    self::assertNotSame('', (string) ($input['field'] ?? ''), sprintf('%s media input %s needs a fal.ai field.', $modelKey, $key));
                    self::assertNotSame('', (string) ($input['label'] ?? ''), sprintf('%s media input %s needs a product label.', $modelKey, $key));

                    if (array_key_exists('limit', $input)) {
                        self::assertGreaterThan(0, (int) $input['limit'], sprintf('%s media input %s needs a positive limit.', $modelKey, $key));
                    }
                }
            }
        }
    }

    public function testEnhancePromptOptionsUseProductFriendlyLabels(): void
    {
        foreach (['base.json'] as $file) {
            foreach ($this->falAiModelsByKey($file) as $modelKey => $model) {
                foreach ($model['config']['params'] ?? [] as $param) {
                    if (($param['key'] ?? null) !== 'enhance_prompt') {
                        continue;
                    }

                    $labels = [];
                    foreach ($param['options'] ?? [] as $option) {
                        $labels[(string) $option['value']] = $option['label'] ?? null;
                    }

                    self::assertSame('On', $labels['1'] ?? null, sprintf('%s enhance_prompt value 1 should be labelled On in %s.', $modelKey, $file));
                    self::assertSame('Off', $labels['0'] ?? null, sprintf('%s enhance_prompt value 0 should be labelled Off in %s.', $modelKey, $file));
                }
            }
        }
    }

    public function testKlingVoiceControlUsesProductParamsOnly(): void
    {
        foreach (['base.json'] as $file) {
            foreach ($this->falAiModelsByKey($file) as $modelKey => $model) {
                if (!str_starts_with($modelKey, 'fal-ai/kling-video/')) {
                    continue;
                }

                $params = $model['config']['params'] ?? [];
                $keys = array_map(static fn(array $param): string => (string) ($param['key'] ?? ''), $params);

                self::assertNotContains('voice_id', $keys, sprintf('%s should not expose raw voice_id in %s.', $modelKey, $file));

                if (!in_array('voice_mode', $keys, true)) {
                    continue;
                }

                $voiceMode = $params[array_search('voice_mode', $keys, true)];
                self::assertSame('Voice', $voiceMode['label'] ?? null, sprintf('%s voice_mode needs a product label in %s.', $modelKey, $file));
                self::assertSame(['auto', 'avatawork', 'record', 'upload'], array_map(
                    static fn(array $option): string => (string) $option['value'],
                    $voiceMode['options'] ?? []
                ));

                $voiceSource = $params[array_search('voice_source_id', $keys, true)] ?? null;
                self::assertSame('hidden', $voiceSource['ui'] ?? null, sprintf('%s voice_source_id must be hidden in %s.', $modelKey, $file));
            }
        }
    }

    public function testFrontendFalAiParameterPresentationCoversCriticalFields(): void
    {
        $root = dirname(__DIR__, 3);
        $modelParams = file_get_contents($root . '/resources/assets/js/app/model-params.js');
        $visualStudio = file_get_contents($root . '/resources/assets/js/app/visual-studio.jsx');

        self::assertStringContainsString("enhance_prompt: { label: 'Enhance prompt'", $modelParams);
        self::assertStringContainsString("tiling_mode: { label: 'Tiling direction'", $modelParams);
        self::assertStringContainsString("H264_output: { label: 'H.264 compatibility'", $modelParams);
        self::assertStringContainsString("H264_output: { label: 'H.264 compatibility', icon: 'ti-movie', group: 'output', control: 'toggle'", $modelParams);
        self::assertStringContainsString("voice_mode: { label: 'Voice'", $modelParams);
        self::assertStringContainsString("voice_source_id: { label: 'Voice sample source'", $modelParams);
        self::assertStringContainsString('prepareKlingVoiceSample', $modelParams);

        self::assertStringContainsString('...(adapter?.model?.config?.json_params || [])', $visualStudio);
        self::assertStringContainsString('createModelParamSummaryItem', $visualStudio);
        self::assertStringContainsString('ModelParamVoiceControl', $visualStudio);
        self::assertStringContainsString('prepareKlingVoiceSample', $visualStudio);
        self::assertStringContainsString('summarizeModelJsonParam', $visualStudio);
        self::assertStringContainsString('Storyboard ${count}', $visualStudio);
        self::assertStringContainsString('LoRA${count > 1 ? \'s\' : \'\'}', $visualStudio);
    }

    public function testFalAiProductMetadataExistsForProductizedModels(): void
    {
        $expected = [
            'fal-ai/bytedance/seedance/v1/pro',
            'bytedance/seedance-2.0/text-to-video',
            'bytedance/seedance-2.0/image-to-video',
            'bytedance/seedance-2.0/reference-to-video',
            'bytedance/seedance-2.0/fast/text-to-video',
            'bytedance/seedance-2.0/fast/image-to-video',
            'bytedance/seedance-2.0/fast/reference-to-video',
            'openai/gpt-image-2',
            'openai/gpt-image-2/edit',
            'ideogram/v4',
            'ideogram/v4/image-to-image',
            'ideogram/v4/lora',
            'ideogram/v4/image-to-image/lora',
            'ideogram/v4/tiling',
            'ideogram/v4/tiling/lora',
            'krea/v2/large/text-to-image',
            'krea/v2/medium/text-to-image',
            'krea/v2/medium/turbo/text-to-image',
            'fal-ai/bytedance/seedream/v5/lite/text-to-image',
            'fal-ai/bytedance/seedream/v5/lite/edit',
            'fal-ai/kling-image/v3/text-to-image',
            'fal-ai/kling-image/v3/image-to-image',
            'fal-ai/kling-image/o1',
            'fal-ai/recraft/v4.1/pro/text-to-image',
            'fal-ai/recraft/v4.1/pro/text-to-vector',
            'fal-ai/recraft/v4.1/text-to-image',
            'fal-ai/recraft/v4.1/text-to-vector',
            'fal-ai/recraft/v4.1/utility/pro/text-to-image',
            'fal-ai/recraft/v4.1/utility/text-to-image',
            'fal-ai/topaz/upscale/image',
            'fal-ai/topaz/upscale/video',
            'kling/v4',
            'kling/v4/video-to-video/edit',
            'fal-ai/kling-video/v3/standard',
            'fal-ai/kling-video/v3/pro',
            'fal-ai/kling-video/v3/4k',
            'fal-ai/kling-video/v3/pro/motion-control',
            'fal-ai/kling-video/o3/standard',
            'fal-ai/kling-video/o3/pro',
            'fal-ai/kling-video/o3/4k',
            'fal-ai/kling-video/o1/image-to-video',
            'fal-ai/kling-video/o1/standard/image-to-video',
            'fal-ai/kling-video/o1/reference-to-video',
            'fal-ai/kling-video/o1/standard/reference-to-video',
            'fal-ai/kling-video/o1/video-to-video/edit',
            'fal-ai/kling-video/o1/standard/video-to-video/edit',
            'fal-ai/kling-video/o1/video-to-video/reference',
            'fal-ai/kling-video/o1/standard/video-to-video/reference',
            'cassetteai/music-generator',
            'fal-ai/elevenlabs/music',
            'fal-ai/lyria2',
            'fal-ai/lyria3',
            'fal-ai/lyria3/pro',
            'cassetteai/sound-effects-generator',
            'fal-ai/elevenlabs/sound-effects/v2',
            'fal-ai/latentsync',
            'fal-ai/sync-lipsync/v2',
            'fal-ai/kling-video/lipsync/audio-to-video',
            'fal-ai/sync-lipsync/v3',
            'fal-ai/musetalk',
            'veed/lipsync',
            'fal-ai/imageutils/rembg',
            'fal-ai/bria/background/remove',
            'fal-ai/object-removal',
            'fal-ai/bria/product-shot',
            'fal-ai/image-editing/face-enhancement',
            'fal-ai/retoucher',
            'fal-ai/fashn/tryon/v1.5',
            'fal-ai/pixverse/swap',
            'fal-ai/pixverse/sound-effects',
        ];
        $allowedWorkflows = [
            'image.create',
            'image.edit',
            'image.pattern',
            'image.vector',
            'image.upscale',
            'image.remove-background',
            'image.remove-object',
            'image.product-shot',
            'image.face-enhance',
            'image.virtual-tryon',
            'audio.music',
            'audio.sound-effect',
            'video.create',
            'video.reference',
            'video.edit',
            'video.motion',
            'video.upscale',
            'video.lipsync',
            'video.swap',
            'video.sound-effects',
        ];

        foreach (['base.json'] as $file) {
            $models = $this->falAiModelsByKey($file);

            self::assertSame(
                [],
                array_values(array_diff($expected, array_keys($models))),
                sprintf('Missing productized fal.ai models in %s.', $file)
            );

            foreach ($expected as $key) {
                $product = $models[$key]['config']['product'] ?? null;

                self::assertIsArray($product, sprintf('%s must define config.product in %s.', $key, $file));
                self::assertNotEmpty($product['family'] ?? null, sprintf('%s needs a product family.', $key));
                self::assertNotEmpty($product['studios'] ?? null, sprintf('%s needs product studios.', $key));
                self::assertNotEmpty($product['workflows'] ?? null, sprintf('%s needs product workflows.', $key));
                $nativeStudio = match ($models[$key]['type'] ?? null) {
                    'video' => 'video',
                    'composition' => 'audio',
                    default => 'image',
                };

                self::assertContains($nativeStudio, $product['studios'], sprintf('%s must appear in its native studio.', $key));

                foreach ($product['workflows'] as $workflow) {
                    self::assertContains($workflow, $allowedWorkflows, sprintf('%s has unknown workflow %s.', $key, $workflow));
                }
            }
        }
    }

    public function testEveryProductizedFalAiModelCanBuildRepresentativePayload(): void
    {
        foreach ($this->falAiModelsByKey('base.json') as $modelKey => $card) {
            if (!isset($card['config']['product'])) {
                continue;
            }

            $params = $this->representativeFalAiParams($card);
            $uploadPaths = $this->representativeFalAiUploadPaths($card);

            foreach ($uploadPaths as $path) {
                $params['images'][] = $this->uploadedFile($path);
            }

            if (($card['type'] ?? null) === 'composition') {
                [$endpoint, $payload] = $this->buildCompositionPayload(
                    $card,
                    $params,
                );
            } elseif (($card['type'] ?? null) === 'image') {
                [$endpoint, $payload] = $this->buildImagePayload(
                    $card,
                    $params,
                    $uploadPaths ? $this->cdnWithUploadedUrls($uploadPaths) : null,
                    $uploadPaths ? $this->createMock(WorkspaceEntity::class) : null,
                    $uploadPaths ? $this->createMock(UserEntity::class) : null,
                );
            } else {
                [$endpoint, $payload] = $this->buildVideoPayload($card, $params);
            }

            self::assertNotSame('', $endpoint, sprintf('%s should build a fal.ai endpoint.', $modelKey));
            self::assertStringStartsWith('/', $endpoint, sprintf('%s should use an absolute fal.ai endpoint.', $modelKey));
            self::assertNotEmpty($payload, sprintf('%s should build a non-empty payload.', $modelKey));

            $this->assertFalAiPayloadContainsConfiguredFields($card, $params, $payload);
        }
    }

    public function testUploadsVideoFrameToFalStorageBeforeBuildingPayload(): void
    {
        $card = $this->falAiCard('fal-ai/wan-pro');
        $contents = $this->pngFixture();
        $client = $this->createMock(FalAiClient::class);
        $client->expects(self::once())
            ->method('uploadFileToCdn')
            ->with($contents, 'provider-image.png', 'image/png')
            ->willReturn('https://v3.fal.media/files/authorized-frame.png');

        [$endpoint, $payload] = $this->buildVideoPayload(
            $card,
            [
                'prompt' => 'Animate this scene',
                'frames' => [$this->uploadedFile('library-frame.png')],
                'aspect_ratio' => '16:9',
            ],
            client: $client,
        );

        self::assertSame('/fal-ai/wan-pro/image-to-video', $endpoint);
        self::assertSame(
            'https://v3.fal.media/files/authorized-frame.png',
            $payload['image_url'],
        );
    }

    public function testBuildsGptImageCreatePayload(): void
    {
        $card = $this->falAiCard('openai/gpt-image-2');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'A precise editorial product shot with clear typography',
            'size' => 'landscape_16_9',
            'quality' => 'high',
            'output_format' => 'webp',
            'num_images' => '3',
        ]);

        self::assertSame('/openai/gpt-image-2', $endpoint);
        self::assertSame('A precise editorial product shot with clear typography', $payload['prompt']);
        self::assertSame('landscape_16_9', $payload['image_size']);
        self::assertArrayNotHasKey('size', $payload);
        self::assertSame('high', $payload['quality']);
        self::assertSame('webp', $payload['output_format']);
        self::assertSame(3, $payload['num_images']);
    }

    public function testAdminSafetySettingReachesFalPayload(): void
    {
        $prompt = ['prompt' => 'A quiet harbour at dawn'];
        $payload = fn(string $key, array $params, bool $safety): array
            => $this->buildImagePayload($this->falAiCard($key), $params, checkSafety: $safety)[1];

        self::assertSame('2', $payload('fal-ai/flux-pro', $prompt, true)['safety_tolerance'] ?? null);
        self::assertSame('6', $payload('fal-ai/flux-pro', $prompt, false)['safety_tolerance'] ?? null);

        foreach (['fal-ai/flux/dev', 'fal-ai/flux/schnell'] as $key) {
            self::assertTrue($payload($key, $prompt, true)['enable_safety_checker'] ?? null, $key);
            self::assertFalse($payload($key, $prompt, false)['enable_safety_checker'] ?? null, $key);
        }

        // Advanced user settings cannot loosen the checker the admin enforces…
        $optOut = $prompt + ['enable_safety_checker' => 'false'];
        self::assertTrue($payload('ideogram/v4', $optOut, true)['enable_safety_checker']);
        self::assertSame(
            '2',
            $payload('fal-ai/image-editing/face-enhancement', ['safety_tolerance' => '6'], true)['safety_tolerance'],
        );

        // …but stay the user's choice when the admin leaves safety off.
        self::assertFalse($payload('ideogram/v4', $optOut, false)['enable_safety_checker']);
        self::assertSame(
            '6',
            $payload('fal-ai/image-editing/face-enhancement', ['safety_tolerance' => '6'], false)['safety_tolerance'],
        );
    }

    public function testBuildsGptImageEditPayloadWithMask(): void
    {
        $cdn = $this->cdnWithUploadedUrls(['source.png', 'mask.png']);
        $card = $this->falAiCard('openai/gpt-image-2/edit');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Replace the sky',
            'quality' => 'high',
            'images' => [$this->uploadedFile('source.png')],
            'media_mask' => [$this->uploadedFile('mask.png')],
        ], $cdn, $this->createMock(WorkspaceEntity::class), $this->createMock(UserEntity::class));

        self::assertSame('/openai/gpt-image-2/edit', $endpoint);
        self::assertSame(
            ['https://fal.cdn.test/1-provider-image.png'],
            $payload['image_urls'],
        );
        self::assertSame(
            'https://fal.cdn.test/2-provider-image.png',
            $payload['mask_url'],
        );
        self::assertSame('high', $payload['quality']);
    }

    public function testBuildsGptImageEditPayloadFromGeneratedSourceImage(): void
    {
        $card = $this->falAiCard('openai/gpt-image-2');
        $source = $this->pngFixture();

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Change the jacket color to red',
            'quality' => 'high',
            'source_image_id' => '018f0000-0000-7000-9000-000000000001',
            'source_image_object_key' => 'generated-source.png',
            'source_image_filename' => 'generated-source.png',
            'source_image_content_type' => 'image/png',
            'source_image_url' => 'http://avatawork.localhost/uploads/generated-source.png',
            'source_image_target' => 'images',
        ], $this->cdnWithSourceFile('generated-source.png', $source));

        self::assertSame('/openai/gpt-image-2/edit', $endpoint);
        self::assertSame(
            ['https://fal.cdn.test/1-provider-source-image.png'],
            $payload['image_urls'],
        );
        self::assertSame('high', $payload['quality']);
        self::assertArrayNotHasKey('source_image_id', $payload);
        self::assertArrayNotHasKey('source_image_url', $payload);
        self::assertArrayNotHasKey('source_image_target', $payload);
        self::assertArrayNotHasKey('source_image_object_key', $payload);
        self::assertStringNotContainsString('avatawork.localhost', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function testDoesNotSendLocalSourceImageUrlToFalAi(): void
    {
        $card = $this->falAiCard('openai/gpt-image-2');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Change the jacket color to red',
            'source_image_url' => 'http://avatawork.localhost/uploads/generated-source.png',
            'source_image_target' => 'images',
        ]);

        self::assertSame('/openai/gpt-image-2', $endpoint);
        self::assertArrayNotHasKey('image_urls', $payload);
        self::assertStringNotContainsString('avatawork.localhost', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('lvh.me', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    public function testBuildsGptImageEditPayloadFromGeneratedSourceImageWithMask(): void
    {
        $cdn = $this->cdnWithUploadedUrls(['mask.png']);
        $card = $this->falAiCard('openai/gpt-image-2');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Replace the background only',
            'source_image_url' => 'https://cdn.test/generated-source.png',
            'source_image_target' => 'images',
            'media_mask' => [$this->uploadedFile('mask.png')],
        ], $cdn, $this->createMock(WorkspaceEntity::class), $this->createMock(UserEntity::class));

        self::assertSame('/openai/gpt-image-2/edit', $endpoint);
        self::assertSame(['https://cdn.test/generated-source.png'], $payload['image_urls']);
        self::assertSame(
            'https://fal.cdn.test/1-provider-image.png',
            $payload['mask_url'],
        );
    }

    public function testBuildsSeedreamEditPayloadWithMultipleImages(): void
    {
        $cdn = $this->cdnWithUploadedUrls(['first.png', 'second.png']);
        $card = $this->falAiCard('fal-ai/bytedance/seedream/v5/lite/edit');

        [, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Put both products on a white seamless background',
            'size' => 'auto_4K',
            'num_images' => '2',
            'enable_safety_checker' => 'true',
            'images' => [
                $this->uploadedFile('first.png'),
                $this->uploadedFile('second.png'),
            ],
        ], $cdn, $this->createMock(WorkspaceEntity::class), $this->createMock(UserEntity::class));

        self::assertSame([
            'https://fal.cdn.test/1-provider-image.png',
            'https://fal.cdn.test/2-provider-image.png',
        ], $payload['image_urls']);
        self::assertSame('auto_4K', $payload['image_size']);
        self::assertArrayNotHasKey('size', $payload);
        self::assertSame(2, $payload['num_images']);
        self::assertTrue($payload['enable_safety_checker']);
    }

    public function testBuildsSeedreamEditPayloadFromCanonicalGeneratedSourceImage(): void
    {
        $card = $this->falAiCard('fal-ai/bytedance/seedream/v5/lite/text-to-image');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Add studio lighting and a cleaner background',
            'source_image_url' => 'https://cdn.test/generated-source.png',
            'source_image_target' => 'images',
        ]);

        self::assertSame('/fal-ai/bytedance/seedream/v5/lite/edit', $endpoint);
        self::assertSame(['https://cdn.test/generated-source.png'], $payload['image_urls']);
        self::assertArrayNotHasKey('source_image_url', $payload);
    }

    public function testBuildsIdeogramImageToImagePayloadFromCanonicalGeneratedSourceImage(): void
    {
        $card = $this->falAiCard('ideogram/v4');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Make it a vintage poster',
            'source_image_url' => 'https://cdn.test/generated-source.png',
            'source_image_target' => 'images',
        ]);

        self::assertSame('/ideogram/v4/image-to-image', $endpoint);
        self::assertSame('https://cdn.test/generated-source.png', $payload['image_url']);
    }

    public function testBuildsKlingImageToImagePayloadFromCanonicalGeneratedSourceImage(): void
    {
        $card = $this->falAiCard('fal-ai/kling-image/v3/text-to-image');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Turn it into a premium fashion editorial',
            'source_image_url' => 'https://cdn.test/generated-source.png',
            'source_image_target' => 'images',
        ]);

        self::assertSame('/fal-ai/kling-image/v3/image-to-image', $endpoint);
        self::assertSame('https://cdn.test/generated-source.png', $payload['image_url']);
    }

    public function testBuildsIdeogramLoraPayload(): void
    {
        $card = $this->falAiCard('ideogram/v4/lora');

        [, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'A clean editorial poster',
            'loras' => '[{"path":"https://example.com/lora.safetensors","scale":0.8}]',
        ]);

        self::assertSame([
            ['path' => 'https://example.com/lora.safetensors', 'scale' => 0.8],
        ], $payload['loras']);
    }

    public function testBuildsIdeogramTilingPayloadWithMask(): void
    {
        $card = $this->falAiCard('ideogram/v4/tiling');

        [, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Seamless textile pattern',
            'tile_image' => 'https://cdn.test/source.png',
            'mask' => 'https://cdn.test/mask.png',
            'tiling_mode' => 'horizontal',
        ]);

        self::assertSame('https://cdn.test/source.png', $payload['image_url']);
        self::assertSame('https://cdn.test/mask.png', $payload['mask_url']);
        self::assertSame('horizontal', $payload['tiling_mode']);
    }

    public function testBuildsKreaStyleReferencePayload(): void
    {
        $card = $this->falAiCard('krea/v2/large/text-to-image');

        [, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'A refined product image',
            'style_references' => [
                'https://cdn.test/style-a.png',
                'https://cdn.test/style-b.png',
            ],
            'styles' => '["editorial"]',
            'moodboards' => '["campaign-board"]',
        ]);

        self::assertSame([
            ['image_url' => 'https://cdn.test/style-a.png', 'strength' => 1],
            ['image_url' => 'https://cdn.test/style-b.png', 'strength' => 1],
        ], $payload['image_style_references']);
        self::assertSame(['editorial'], $payload['styles']);
        self::assertSame(['campaign-board'], $payload['moodboards']);
    }

    public function testBuildsRecraftTextToImagePayloadWithColors(): void
    {
        $card = $this->falAiCard('fal-ai/recraft/v4.1/text-to-image');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'A clean brand campaign visual',
            'image_size' => 'landscape_16_9',
            'colors' => '[{"r":255,"g":120,"b":0},{"r":20,"g":80,"b":220}]',
            'background_color' => '{"r":255,"g":255,"b":255}',
            'enable_safety_checker' => 'false',
        ], checkSafety: false);

        self::assertSame('/fal-ai/recraft/v4.1/text-to-image', $endpoint);
        self::assertSame('landscape_16_9', $payload['image_size']);
        self::assertSame([
            ['r' => 255, 'g' => 120, 'b' => 0],
            ['r' => 20, 'g' => 80, 'b' => 220],
        ], $payload['colors']);
        self::assertSame(['r' => 255, 'g' => 255, 'b' => 255], $payload['background_color']);
        self::assertFalse($payload['enable_safety_checker']);
    }

    public function testBuildsRecraftCustomImageSizePayload(): void
    {
        $card = $this->falAiCard('fal-ai/recraft/v4.1/pro/text-to-image');

        [, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'A print-ready key visual',
            'image_size' => 'square_hd',
            'custom_image_size' => '{"width":2048,"height":1536}',
        ]);

        self::assertSame(['width' => 2048, 'height' => 1536], $payload['image_size']);
    }

    public function testBuildsRecraftVectorPayload(): void
    {
        $card = $this->falAiCard('fal-ai/recraft/v4.1/pro/text-to-vector');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'A minimal vector fox mascot',
            'image_size' => 'square_hd',
        ]);

        self::assertSame('/fal-ai/recraft/v4.1/pro/text-to-vector', $endpoint);
        self::assertSame('square_hd', $payload['image_size']);
    }

    public function testBuildsTopazImageUpscalePayload(): void
    {
        $cdn = $this->cdnWithUploadedUrls(['topaz-input.png']);
        $card = $this->falAiCard('fal-ai/topaz/upscale/image');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'images' => [$this->uploadedFile('topaz-input.png')],
            'topaz_model' => 'Recovery V2',
            'upscale_factor' => '4',
            'crop_to_fill' => 'true',
            'output_format' => 'png',
            'subject_detection' => 'Foreground',
            'face_enhancement' => 'false',
            'face_enhancement_strength' => '0.8',
            'sharpen' => '0.6',
            'denoise' => '0.4',
            'fix_compression' => '0.3',
            'prompt' => 'Restore crisp product detail',
            'autoprompt' => 'true',
            'detail' => '0.7',
        ], $cdn, $this->createMock(WorkspaceEntity::class), $this->createMock(UserEntity::class));

        self::assertSame('/fal-ai/topaz/upscale/image', $endpoint);
        self::assertSame(
            'https://fal.cdn.test/1-provider-image.png',
            $payload['image_url'],
        );
        self::assertSame('Recovery V2', $payload['model']);
        self::assertSame(4.0, $payload['upscale_factor']);
        self::assertTrue($payload['crop_to_fill']);
        self::assertSame('png', $payload['output_format']);
        self::assertSame('Foreground', $payload['subject_detection']);
        self::assertFalse($payload['face_enhancement']);
        self::assertSame(0.8, $payload['face_enhancement_strength']);
        self::assertSame(0.6, $payload['sharpen']);
        self::assertSame(0.4, $payload['denoise']);
        self::assertSame(0.3, $payload['fix_compression']);
        self::assertSame('Restore crisp product detail', $payload['prompt']);
        self::assertTrue($payload['autoprompt']);
        self::assertSame(0.7, $payload['detail']);
        self::assertArrayNotHasKey('sync_mode', $payload);
    }

    public function testBuildsTopazVideoUpscalePayload(): void
    {
        $card = $this->falAiCard('fal-ai/topaz/upscale/video');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/source.mp4',
            'topaz_model' => 'Gaia 2',
            'upscale_factor' => '2.5',
            'target_fps' => '60',
            'compression' => '0.2',
            'noise' => '0.3',
            'halo' => '0.4',
            'grain' => '0.1',
            'recover_detail' => '0.8',
            'H264_output' => 'true',
        ]);

        self::assertSame('/fal-ai/topaz/upscale/video', $endpoint);
        self::assertSame('https://cdn.test/source.mp4', $payload['video_url']);
        self::assertSame('Gaia 2', $payload['model']);
        self::assertSame(2.5, $payload['upscale_factor']);
        self::assertSame(60, $payload['target_fps']);
        self::assertSame(0.2, $payload['compression']);
        self::assertSame(0.3, $payload['noise']);
        self::assertSame(0.4, $payload['halo']);
        self::assertSame(0.1, $payload['grain']);
        self::assertSame(0.8, $payload['recover_detail']);
        self::assertTrue($payload['H264_output']);
        self::assertArrayNotHasKey('prompt', $payload);
    }

    public function testSeedance25TakesReferenceVideosWithItsPicturesAsReferences(): void
    {
        $card = $this->falAiCard('bytedance/seedance-2.5');

        // One picture alone would be a start frame; with a reference video both
        // go to the reference endpoint, the picture as @Image1 (27/10).
        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'The woman of @image1 dances like in @video1',
            'frame_urls' => ['https://cdn.test/woman.png'],
            'reference_videos' => ['https://cdn.test/dance.mp4'],
        ]);

        self::assertSame('/bytedance/seedance-2.5/reference-to-video', $endpoint);
        self::assertSame(['https://cdn.test/woman.png'], $payload['image_urls']);
        self::assertSame(['https://cdn.test/dance.mp4'], $payload['video_urls']);
        self::assertArrayNotHasKey('image_url', $payload);
        self::assertSame('The woman of @Image1 dances like in @Video1', $payload['prompt']);
    }

    public function testAMusicInSectionsIsSentAsItsPlanAndPricedByItsLength(): void
    {
        // t17, 30/09: the music written to the cut goes as ElevenLabs' composition plan, priced on the sum of its sections.
        $card = $this->falAiCard('fal-ai/elevenlabs/music/v2.5');
        $plan = ['chunks' => [['text' => '[Intro]', 'duration_ms' => 8000, 'positive_styles' => ['warm afro-pop']], ['text' => '[Signature]', 'duration_ms' => 4500, 'positive_styles' => ['ring-out']]]];

        [$endpoint, $payload] = $this->buildCompositionPayload($card, ['composition_plan' => $plan]);

        self::assertSame('/fal-ai/elevenlabs/music/v2.5', $endpoint);
        self::assertSame($plan, $payload['composition_plan']);
        self::assertArrayNotHasKey('prompt', $payload);
        // Not even the registry's default length: ElevenLabs refuses it beside a plan.
        [, $v1] = $this->buildCompositionPayload($this->falAiCard('fal-ai/elevenlabs/music'), ['composition_plan' => ['sections' => []], 'respect_sections_durations' => true]);
        self::assertArrayNotHasKey('music_length_ms', $v1);
        self::assertArrayNotHasKey('force_instrumental', $v1);
        self::assertTrue($v1['respect_sections_durations']);
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->willReturnCallback(fn ($key) => $this->registryData('base.json')[$key] ?? null);
        $registry->method('offsetExists')->willReturn(true);
        $service = new FalAiCompositionService($this->createMock(FalAiClient::class), $this->mediaFetcher('', 'audio/mpeg'), $this->createMock(StreamFactoryInterface::class),
            $this->createMock(CostCalculator::class), $registry);
        self::assertSame(12.5, $service->units(new Model('fal-ai/elevenlabs/music/v2.5'), ['composition_plan' => $plan]));
        self::assertSame(6.0, $service->units(new Model('fal-ai/elevenlabs/sound-effects/v2'), ['duration_seconds' => 6]), 'a 6 s effect is not priced as 1 s');
    }

    public function testADetouredShotAlwaysComesBackOnGreenInH264(): void
    {
        // t16, 30/09: the chroma key of the edit takes the detoured subject on plain green, whatever is asked.
        $card = $this->falAiCard('bria/video/background-removal/v3');

        [$endpoint, $payload] = $this->buildVideoPayload($card, ['video' => 'https://cdn.test/source.mp4', 'background_color' => 'Black']);

        self::assertSame('/bria/video/background-removal/v3', $endpoint);
        self::assertSame('https://cdn.test/source.mp4', $payload['video_url']);
        self::assertSame(['Green', 'mp4_h264', true], [$payload['background_color'], $payload['output_container_and_codec'], $payload['preserve_audio']]);
    }

    public function testFluxVideoUpscaleIsFaithfulUnlessCreativeIsChosen(): void
    {
        // 23/10: fal applies Creative, dearer, when creativity is not sent; Yves wants Faithful by default.
        $card = $this->falAiCard('blackforestlabs/flux-video-upscale');

        [, $payload] = $this->buildVideoPayload($card, ['video' => 'https://cdn.test/source.mp4']);
        self::assertSame(0, $payload['creativity']);

        [, $payload] = $this->buildVideoPayload($card, ['video' => 'https://cdn.test/source.mp4', 'creativity' => '1']);
        self::assertSame(1, $payload['creativity']);
    }

    public function testBuildsTopazVideoUpscalePayloadFromSourceVideo(): void
    {
        $card = $this->falAiCard('fal-ai/topaz/upscale/video');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'source_video_id' => 'generated-video',
            'source_video_url' => 'https://cdn.test/generated.mp4',
            'source_video_target' => 'media:video',
            'topaz_model' => 'Gaia 2',
        ]);

        self::assertSame('/fal-ai/topaz/upscale/video', $endpoint);
        self::assertSame('https://cdn.test/generated.mp4', $payload['video_url']);
        self::assertSame('Gaia 2', $payload['model']);
        self::assertArrayNotHasKey('source_video_id', $payload);
        self::assertArrayNotHasKey('source_video_url', $payload);
        self::assertArrayNotHasKey('source_video_target', $payload);
    }

    public function testBuildsCassetteMusicPayload(): void
    {
        $card = $this->falAiCard('cassetteai/music-generator');

        [$endpoint, $payload] = $this->buildCompositionPayload($card, [
            'prompt' => 'Energetic premium brand anthem',
            'duration' => '60',
            'seed' => '12345',
        ]);

        self::assertSame('/cassetteai/music-generator', $endpoint);
        self::assertSame('Energetic premium brand anthem', $payload['prompt']);
        self::assertSame(60, $payload['duration']);
        self::assertSame(12345, $payload['seed']);
    }

    public function testBuildsElevenLabsSoundEffectPayload(): void
    {
        $card = $this->falAiCard('fal-ai/elevenlabs/sound-effects/v2');

        [$endpoint, $payload] = $this->buildCompositionPayload($card, [
            'prompt' => 'Soft cinematic whoosh transition',
            'duration_seconds' => '4.5',
            'prompt_influence' => '0.7',
            'loop' => 'true',
        ]);

        self::assertSame('/fal-ai/elevenlabs/sound-effects/v2', $endpoint);
        self::assertSame('Soft cinematic whoosh transition', $payload['text']);
        self::assertSame(4.5, $payload['duration_seconds']);
        self::assertSame(0.7, $payload['prompt_influence']);
        self::assertTrue($payload['loop']);
    }

    public function testBuildsGoogleLyriaPayload(): void
    {
        $card = $this->falAiCard('fal-ai/lyria3/pro');

        [$endpoint, $payload] = $this->buildCompositionPayload($card, [
            'prompt' => 'A hopeful Afropop anthem with warm vocals and a premium brand feel',
            'negative_prompt' => 'distorted vocals, harsh percussion',
        ]);

        self::assertSame('/fal-ai/lyria3/pro', $endpoint);
        self::assertSame('A hopeful Afropop anthem with warm vocals and a premium brand feel', $payload['prompt']);
        self::assertSame('distorted vocals, harsh percussion', $payload['negative_prompt']);
    }

    public function testNamesTheFieldFalReportsMissing(): void
    {
        $client = new FalAiClient($this->createMock(ClientInterface::class), $this->createMock(RequestFactoryInterface::class), $this->createMock(StreamFactoryInterface::class), 'fal-key');

        self::assertSame('Field required: image_urls', $client->normalizeProviderError(
            [(object) ['type' => 'missing', 'loc' => ['body', 'image_urls'], 'msg' => 'Field required']], 'failed'));
        self::assertSame('Bad request', $client->normalizeProviderError((object) ['loc' => ['body'], 'msg' => 'Bad request'], 'failed'));
        // Kling O1 Image ne part plus sans ses images de référence : le registre le dit avant fal.
        self::assertContains('references', $this->falAiCard('fal-ai/kling-image/o1')['config']['product']['required_inputs']);
    }

    public function testNormalizesFalAiCompositionContentPolicyErrors(): void
    {
        $client = new FalAiClient(
            $this->createMock(ClientInterface::class),
            $this->createMock(RequestFactoryInterface::class),
            $this->createMock(StreamFactoryInterface::class),
            'fal-key'
        );

        $message = $client->normalizeProviderError((object) [
            'type' => 'content_policy_violation',
            'msg' => 'The content could be flagged by a content checker.',
            'extra_info' => (object) [
                'prompt_suggestion' => 'A vibrant pop-funk track with crisp percussion and bright vocal energy.',
            ],
        ], 'Fal AI composition failed.');

        self::assertStringContainsString('This request was blocked', $message);
        self::assertStringContainsString('Suggestion: A vibrant pop-funk track', $message);
    }

    public function testBuildsLatentSyncLipSyncPayload(): void
    {
        $card = $this->falAiCard('fal-ai/latentsync');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/speaker.mp4',
            'audio' => 'https://cdn.test/voice.mp3',
            'guidance_scale' => '2.0',
        ]);

        self::assertSame('/fal-ai/latentsync', $endpoint);
        self::assertSame('https://cdn.test/speaker.mp4', $payload['video_url']);
        self::assertSame('https://cdn.test/voice.mp3', $payload['audio_url']);
        self::assertSame(2.0, $payload['guidance_scale']);
        self::assertArrayNotHasKey('prompt', $payload);
    }

    public function testBuildsLatentSyncLipSyncPayloadFromSourceAudio(): void
    {
        $card = $this->falAiCard('fal-ai/latentsync');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/speaker.mp4',
            'source_audio_id' => 'generated-composition',
            'source_audio_url' => 'https://cdn.test/music.mp3',
            'source_audio_target' => 'media:audio',
        ]);

        self::assertSame('/fal-ai/latentsync', $endpoint);
        self::assertSame('https://cdn.test/speaker.mp4', $payload['video_url']);
        self::assertSame('https://cdn.test/music.mp3', $payload['audio_url']);
        self::assertArrayNotHasKey('source_audio_id', $payload);
        self::assertArrayNotHasKey('source_audio_url', $payload);
        self::assertArrayNotHasKey('source_audio_target', $payload);
    }

    public function testBuildsSyncLipsyncV3Payload(): void
    {
        $card = $this->falAiCard('fal-ai/sync-lipsync/v3');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/speaker.mp4',
            'audio' => 'https://cdn.test/dialogue.wav',
            'sync_mode' => 'loop',
        ]);

        self::assertSame('/fal-ai/sync-lipsync/v3', $endpoint);
        self::assertSame('https://cdn.test/speaker.mp4', $payload['video_url']);
        self::assertSame('https://cdn.test/dialogue.wav', $payload['audio_url']);
        self::assertSame('loop', $payload['sync_mode']);
    }

    public function testBuildsMuseTalkLipSyncPayload(): void
    {
        $card = $this->falAiCard('fal-ai/musetalk');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/talking-head.mp4',
            'audio' => 'https://cdn.test/voice.mp3',
        ]);

        self::assertSame('/fal-ai/musetalk', $endpoint);
        self::assertSame('https://cdn.test/talking-head.mp4', $payload['source_video_url']);
        self::assertSame('https://cdn.test/voice.mp3', $payload['audio_url']);
    }

    public function testBuildsVeedLipSyncPayload(): void
    {
        $card = $this->falAiCard('veed/lipsync');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/presenter.mp4',
            'audio' => 'https://cdn.test/narration.mp3',
        ]);

        self::assertSame('/veed/lipsync', $endpoint);
        self::assertSame('https://cdn.test/presenter.mp4', $payload['video_url']);
        self::assertSame('https://cdn.test/narration.mp3', $payload['audio_url']);
    }

    public function testBuildsRemoveBackgroundPayload(): void
    {
        $card = $this->falAiCard('fal-ai/imageutils/rembg');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'image' => 'https://cdn.test/product.png',
            'crop_to_bbox' => 'true',
        ]);

        self::assertSame('/fal-ai/imageutils/rembg', $endpoint);
        self::assertSame('https://cdn.test/product.png', $payload['image_url']);
        self::assertTrue($payload['crop_to_bbox']);
    }

    public function testBuildsObjectRemovalPayload(): void
    {
        $card = $this->falAiCard('fal-ai/object-removal');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Remove the bag from the scene',
            'image' => 'https://cdn.test/scene.png',
            'object_removal_quality' => 'best_quality',
            'mask_expansion' => '12',
        ]);

        self::assertSame('/fal-ai/object-removal', $endpoint);
        self::assertSame('https://cdn.test/scene.png', $payload['image_url']);
        self::assertSame('Remove the bag from the scene', $payload['prompt']);
        self::assertSame('best_quality', $payload['model']);
        self::assertSame(12, $payload['mask_expansion']);
    }

    public function testBuildsProductShotPayloadWithSceneDescription(): void
    {
        $card = $this->falAiCard('fal-ai/bria/product-shot');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Place the bottle on a polished marble bathroom counter',
            'image' => 'https://cdn.test/bottle.png',
            'reference_image' => 'https://cdn.test/style-reference.png',
            'optimize_description' => 'true',
            'num_results' => '2',
            'shot_size' => '[1000,1000]',
        ]);

        self::assertSame('/fal-ai/bria/product-shot', $endpoint);
        self::assertSame('https://cdn.test/bottle.png', $payload['image_url']);
        self::assertSame('https://cdn.test/style-reference.png', $payload['ref_image_url']);
        self::assertSame('Place the bottle on a polished marble bathroom counter', $payload['scene_description']);
        self::assertTrue($payload['optimize_description']);
        self::assertSame(2, $payload['num_results']);
        self::assertSame([1000, 1000], $payload['shot_size']);
        self::assertArrayNotHasKey('prompt', $payload);
        self::assertArrayNotHasKey('num_images', $payload);
    }

    public function testBuildsVirtualTryOnPayload(): void
    {
        $card = $this->falAiCard('fal-ai/fashn/tryon/v1.5');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'model_image' => 'https://cdn.test/model.png',
            'garment_image' => 'https://cdn.test/dress.png',
            'category' => 'auto',
            'mode' => 'performance',
            'num_samples' => '2',
        ]);

        self::assertSame('/fal-ai/fashn/tryon/v1.5', $endpoint);
        self::assertSame('https://cdn.test/model.png', $payload['model_image']);
        self::assertSame('https://cdn.test/dress.png', $payload['garment_image']);
        self::assertSame('auto', $payload['category']);
        self::assertSame('performance', $payload['mode']);
        self::assertSame(2, $payload['num_samples']);
    }

    public function testBuildsPixverseSwapPayload(): void
    {
        $card = $this->falAiCard('fal-ai/pixverse/swap');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/source.mp4',
            'image' => 'https://cdn.test/face.png',
            'mode' => 'person',
            'original_sound_switch' => 'true',
        ]);

        self::assertSame('/fal-ai/pixverse/swap', $endpoint);
        self::assertSame('https://cdn.test/source.mp4', $payload['video_url']);
        self::assertSame('https://cdn.test/face.png', $payload['image_url']);
        self::assertSame('person', $payload['mode']);
        self::assertTrue($payload['original_sound_switch']);
    }

    public function testBuildsPixverseSoundEffectsPayload(): void
    {
        $card = $this->falAiCard('fal-ai/pixverse/sound-effects');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'video' => 'https://cdn.test/action.mp4',
            'prompt' => 'Add cinematic impacts and soft cloth movement',
            'original_sound_switch' => 'false',
        ]);

        self::assertSame('/fal-ai/pixverse/sound-effects', $endpoint);
        self::assertSame('https://cdn.test/action.mp4', $payload['video_url']);
        self::assertSame('Add cinematic impacts and soft cloth movement', $payload['prompt']);
        self::assertFalse($payload['original_sound_switch']);
    }

    public function testGeneratesTopazVideoWithoutPrompt(): void
    {
        $card = $this->falAiCard('fal-ai/topaz/upscale/video');
        $estimate = new CreditCount(1);

        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([
            [
                'key' => 'falai',
                'models' => [$card],
            ],
        ]);

        $calc = $this->createMock(CostCalculator::class);
        $calc->method('estimate')->willReturn($estimate);

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->method('hasSufficientCredit')->willReturn(true);
        $workspace->expects(self::once())->method('allocate')->with($estimate);

        $client = $this->createMock(FalAiClient::class);
        $client
            ->expects(self::once())
            ->method('sendRequest')
            ->with(
                'POST',
                '/fal-ai/topaz/upscale/video',
                self::callback(fn(array $payload): bool => ($payload['video_url'] ?? null) === 'https://cdn.test/source.mp4'),
                self::anything()
            )
            ->willReturn($this->responseWithBody(json_encode([
                'request_id' => 'topaz-video-request',
                'response_url' => 'https://queue.fal.run/topaz-video-request',
            ], JSON_THROW_ON_ERROR)));

        $service = new VideoService(
            $client,
            new Helper('example.test', '1'),
            $calc,
            $registry,
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );

        $entity = $service->generateVideo(
            $workspace,
            $this->createMock(UserEntity::class),
            new Model('fal-ai/topaz/upscale/video'),
            ['video' => 'https://cdn.test/source.mp4']
        );

        self::assertSame(State::QUEUED, $entity->getState());
    }

    public function testBuildsKlingV3StartAndEndFramePayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/v3/pro');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'A cinematic reveal',
            'frame_urls' => [
                'https://cdn.test/start.png',
                'https://cdn.test/end.png',
            ],
        ]);

        self::assertSame('/fal-ai/kling-video/v3/pro/image-to-video', $endpoint);
        self::assertSame('https://cdn.test/start.png', $payload['start_image_url']);
        self::assertSame('https://cdn.test/end.png', $payload['end_image_url']);
    }

    public function testBuildsSeedanceReferencePayloadFromPromptTags(): void
    {
        $card = $this->falAiCard('bytedance/seedance-2.0/text-to-video');
        $frames = [
            'https://cdn.test/subject.png',
            'https://cdn.test/style.png',
            'https://cdn.test/location.png',
        ];

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Keep #image1 consistent with @IMAGE2 inside @image3',
            'frame_urls' => $frames,
        ]);

        self::assertSame('/bytedance/seedance-2.0/reference-to-video', $endpoint);
        self::assertSame(
            'Keep @Image1 consistent with @Image2 inside @Image3',
            $payload['prompt']
        );
        self::assertSame($frames, $payload['image_urls']);
    }

    public function testBuildsKlingV3ElementPayloadFromPromptTags(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/v3/pro');
        $frames = [
            'https://cdn.test/start.png',
            'https://cdn.test/end.png',
            'https://cdn.test/subject.png',
            'https://cdn.test/prop.png',
        ];

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Move #image1 towards @ELEMENT2',
            'frame_urls' => $frames,
        ]);

        self::assertSame('/fal-ai/kling-video/v3/pro/image-to-video', $endpoint);
        self::assertSame('Move @Element1 towards @Element2', $payload['prompt']);
        self::assertSame($frames[0], $payload['start_image_url']);
        self::assertSame(
            array_map(
                static fn(string $url): array => [
                    'frontal_image_url' => $url,
                    'reference_image_urls' => [$url],
                ],
                $frames
            ),
            $payload['elements']
        );
    }

    public function testBuildsKlingVoiceControlPayloadWithResolvedVoiceOnly(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/v3/pro');
        $params = [
            'prompt' => 'A cinematic conversation',
            'generate_audio' => 'true',
            'voice_mode' => 'avatawork',
            'voice_source_id' => 'safe-ui-reference',
        ];
        $workspace = $this->createMock(WorkspaceEntity::class);
        $user = $this->createMock(UserEntity::class);

        $voices = $this->createMock(KlingVoiceService::class);
        $voices->expects(self::once())
            ->method('resolveVoiceId')
            ->with($card, $params, $workspace, $user)
            ->willReturn('829877809978941442');

        $service = new VideoService(
            $this->createMock(FalAiClient::class),
            new Helper('example.test', '1'),
            $this->createMock(CostCalculator::class),
            $this->createMock(ModelRegistry::class),
            $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $voices,
        );

        $method = new ReflectionMethod($service, 'buildRequestPayload');
        $method->setAccessible(true);

        [, $payload] = $method->invoke($service, $card, new Model($card['key']), $params, $workspace, $user);

        self::assertSame('829877809978941442', $payload['voice_id']);
        self::assertArrayNotHasKey('voice_mode', $payload);
        self::assertArrayNotHasKey('voice_source_id', $payload);
    }

    public function testBuildsKlingO1ImagePayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-image/o1');

        [$endpoint, $payload] = $this->buildImagePayload($card, [
            'prompt' => 'Put @Image1 into @Image2 with @Element1 holding it',
            'references' => [
                'https://cdn.test/reference-a.png',
                'https://cdn.test/reference-b.png',
            ],
            'elements' => '[{"frontal_image_url":"https://cdn.test/front.png","reference_image_urls":["https://cdn.test/side.png"]}]',
            'resolution' => '2K',
            'num_images' => '2',
            'aspect_ratio' => 'auto',
            'output_format' => 'webp',
            'sync_mode' => 'false',
        ]);

        self::assertSame('/fal-ai/kling-image/o1', $endpoint);
        self::assertSame([
            'https://cdn.test/reference-a.png',
            'https://cdn.test/reference-b.png',
        ], $payload['image_urls']);
        self::assertSame([
            [
                'frontal_image_url' => 'https://cdn.test/front.png',
                'reference_image_urls' => ['https://cdn.test/side.png'],
            ],
        ], $payload['elements']);
        self::assertSame('2K', $payload['resolution']);
        self::assertSame(2, $payload['num_images']);
        self::assertSame('auto', $payload['aspect_ratio']);
        self::assertSame('webp', $payload['output_format']);
        self::assertFalse($payload['sync_mode']);
    }

    public function testBuildsKlingO1FlfvPayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/o1/image-to-video');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Transition from @Image1 to @Image2',
            'frame_urls' => [
                'https://cdn.test/start.png',
                'https://cdn.test/end.png',
            ],
            'duration' => '10',
        ]);

        self::assertSame('/fal-ai/kling-video/o1/image-to-video', $endpoint);
        self::assertSame('https://cdn.test/start.png', $payload['start_image_url']);
        self::assertSame('https://cdn.test/end.png', $payload['end_image_url']);
        self::assertSame('10', $payload['duration']);
    }

    public function testBuildsKlingO1VideoEditPayloadFromSourceVideo(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/o1/image-to-video');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Remove the logo from this video',
            'source_video_id' => 'generated-video',
            'source_video_url' => 'https://cdn.test/generated.mp4',
            'source_video_target' => 'media:video',
            'duration' => '5',
        ]);

        self::assertSame('/fal-ai/kling-video/o1/video-to-video/edit', $endpoint);
        self::assertSame('https://cdn.test/generated.mp4', $payload['video_url']);
        self::assertSame('Remove the logo from this video', $payload['prompt']);
        self::assertSame('5', $payload['duration']);
        self::assertArrayNotHasKey('source_video_id', $payload);
        self::assertArrayNotHasKey('source_video_url', $payload);
        self::assertArrayNotHasKey('source_video_target', $payload);
    }

    public function testReuploadsLocalSourceVideoBeforeFalAiPayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/o1/image-to-video');
        $video = $this->mp4Fixture();
        $cdn = $this->cdnWithSourceFile('local/source.mp4', $video);
        $client = $this->createMock(FalAiClient::class);
        $client->expects(self::once())
            ->method('uploadFileToCdn')
            ->with($video, 'provider-source-video.mp4', 'video/mp4')
            ->willReturn('https://fal.cdn.test/source.mp4');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Edit this local generated video',
            'source_video_id' => 'generated-video',
            'source_video_url' => 'http://avatawork.lvh.me/uploads/source.mp4',
            'source_video_object_key' => 'local/source.mp4',
            'source_video_filename' => 'source.mp4',
            'source_video_content_type' => 'video/mp4',
            'source_video_target' => 'media:video',
        ], $cdn, $this->createMock(WorkspaceEntity::class), $this->createMock(UserEntity::class), $client);

        self::assertSame('/fal-ai/kling-video/o1/video-to-video/edit', $endpoint);
        self::assertSame('https://fal.cdn.test/source.mp4', $payload['video_url']);
    }

    public function testBuildsKlingO1ReferenceImageToVideoPayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/o1/reference-to-video');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Take @Image1 as the start frame and keep @Element1 consistent',
            'references' => [
                'https://cdn.test/start.png',
                'https://cdn.test/style.png',
            ],
            'elements' => '[{"frontal_image_url":"https://cdn.test/front.png","reference_image_urls":["https://cdn.test/ref.png"]}]',
            'duration' => '8',
            'aspect_ratio' => '9:16',
        ]);

        self::assertSame('/fal-ai/kling-video/o1/reference-to-video', $endpoint);
        self::assertSame([
            'https://cdn.test/start.png',
            'https://cdn.test/style.png',
        ], $payload['image_urls']);
        self::assertSame([
            [
                'frontal_image_url' => 'https://cdn.test/front.png',
                'reference_image_urls' => ['https://cdn.test/ref.png'],
            ],
        ], $payload['elements']);
        self::assertSame('8', $payload['duration']);
        self::assertSame('9:16', $payload['aspect_ratio']);
    }

    public function testBuildsKlingO1ReferenceVideoToVideoPayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/o1/video-to-video/reference');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Based on @Video1, generate the next shot with @Image1 and @Element1',
            'video' => 'https://cdn.test/source.mp4',
            'references' => ['https://cdn.test/style.png'],
            'elements' => '[{"frontal_image_url":"https://cdn.test/front.png","reference_image_urls":["https://cdn.test/ref.png"]}]',
            'keep_audio' => 'true',
            'aspect_ratio' => 'auto',
            'duration' => '6',
        ]);

        self::assertSame('/fal-ai/kling-video/o1/video-to-video/reference', $endpoint);
        self::assertSame('https://cdn.test/source.mp4', $payload['video_url']);
        self::assertSame(['https://cdn.test/style.png'], $payload['image_urls']);
        self::assertSame([
            [
                'frontal_image_url' => 'https://cdn.test/front.png',
                'reference_image_urls' => ['https://cdn.test/ref.png'],
            ],
        ], $payload['elements']);
        self::assertTrue($payload['keep_audio']);
        self::assertSame('auto', $payload['aspect_ratio']);
        self::assertSame('6', $payload['duration']);
    }

    public function testBuildsKlingO3ImageToVideoPayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/o3/standard');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Animate this shot',
            'frame_urls' => [
                'https://cdn.test/start.png',
                'https://cdn.test/end.png',
            ],
        ]);

        self::assertSame('/fal-ai/kling-video/o3/standard/image-to-video', $endpoint);
        self::assertSame('https://cdn.test/start.png', $payload['image_url']);
        self::assertSame('https://cdn.test/end.png', $payload['end_image_url']);
    }

    public function testBuildsKlingO3ReferencePayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/o3/pro');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Make a brand film with these references',
            'references' => [
                'https://cdn.test/ref-a.png',
                'https://cdn.test/ref-b.png',
            ],
            'elements' => '[{"image_url":"https://cdn.test/ref-a.png","text":"hero product"}]',
        ]);

        self::assertSame('/fal-ai/kling-video/o3/pro/reference-to-video', $endpoint);
        self::assertSame([
            'https://cdn.test/ref-a.png',
            'https://cdn.test/ref-b.png',
        ], $payload['image_urls']);
        self::assertSame([
            ['image_url' => 'https://cdn.test/ref-a.png', 'text' => 'hero product'],
        ], $payload['elements']);
    }

    public function testRoutesKling4ToTheEndpointItsInputsNeed(): void
    {
        // 21/10 : Kling 4.0, quatre points d'accès chez fal, la durée en nombre entier.
        $card = $this->falAiCard('kling/v4');

        [$endpoint, $payload] = $this->buildVideoPayload($card, ['prompt' => 'A lighthouse at dusk', 'duration' => '12', 'resolution' => '720p', 'aspect_ratio' => '21:9']);
        self::assertSame('/kling/v4/text-to-video', $endpoint);
        self::assertSame(['prompt' => 'A lighthouse at dusk', 'aspect_ratio' => '21:9', 'resolution' => '720p', 'duration' => 12], $payload);

        [$endpoint, $payload] = $this->buildVideoPayload($card, ['prompt' => 'Day to night', 'frame_urls' => ['https://cdn.test/start.png', 'https://cdn.test/end.png']]);
        self::assertSame('/kling/v4/image-to-video', $endpoint);
        self::assertSame('https://cdn.test/start.png', $payload['start_image_url']);
        self::assertSame('https://cdn.test/end.png', $payload['end_image_url']);

        $frames = ['https://cdn.test/a.png', 'https://cdn.test/b.png', 'https://cdn.test/c.png'];
        [$endpoint, $payload] = $this->buildVideoPayload($card, ['prompt' => '#image1 meets @image2 in @image3', 'frame_urls' => $frames]);
        self::assertSame('/kling/v4/reference-to-video', $endpoint);
        self::assertSame('@Image1 meets @Image2 in @Image3', $payload['prompt']);
        self::assertSame($frames, $payload['image_urls']);

        [$endpoint, $payload] = $this->buildVideoPayload($card, ['prompt' => 'Dance like @Video1', 'reference_videos' => ['https://cdn.test/dance.mp4']]);
        self::assertSame('/kling/v4/reference-to-video', $endpoint);
        self::assertSame(['https://cdn.test/dance.mp4'], $payload['video_urls']);

        [$endpoint, $payload] = $this->buildVideoPayload($card, ['multi_prompt' => '[{"prompt":"Wide shot","duration":4},{"prompt":"Close-up","duration":3}]']);
        self::assertSame('/kling/v4/text-to-video', $endpoint);
        self::assertSame([['prompt' => 'Wide shot', 'duration' => 4], ['prompt' => 'Close-up', 'duration' => 3]], $payload['multi_prompt']);

        [$endpoint, $payload] = $this->buildVideoPayload($this->falAiCard('kling/v4/video-to-video/edit'), [
            'prompt' => 'Turn @Video1 into winter',
            'video' => 'https://cdn.test/source.mp4',
            'references' => ['https://cdn.test/snow.png'],
        ]);
        self::assertSame('/kling/v4/video-to-video/edit', $endpoint);
        self::assertSame('https://cdn.test/source.mp4', $payload['video_url']);
        self::assertSame(['https://cdn.test/snow.png'], $payload['image_urls']);
    }

    public function testBuildsKlingMotionControlPayload(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/v3/pro/motion-control');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'prompt' => 'Follow the exact motion path',
            'image' => 'https://cdn.test/pose.png',
            'video' => 'https://cdn.test/motion.mp4',
        ]);

        self::assertSame('/fal-ai/kling-video/v3/pro/motion-control', $endpoint);
        self::assertSame('https://cdn.test/pose.png', $payload['image_url']);
        self::assertSame('https://cdn.test/motion.mp4', $payload['video_url']);
    }

    public function testBuildsKlingMultiPromptPayloadWithoutPrompt(): void
    {
        $card = $this->falAiCard('fal-ai/kling-video/v3/standard');

        [$endpoint, $payload] = $this->buildVideoPayload($card, [
            'multi_prompt' => '[{"timestamp":0,"prompt":"Wide shot"},{"timestamp":4,"prompt":"Close-up"}]',
        ]);

        self::assertSame('/fal-ai/kling-video/v3/standard/text-to-video', $endpoint);
        self::assertArrayNotHasKey('prompt', $payload);
        self::assertSame([
            ['timestamp' => 0, 'prompt' => 'Wide shot'],
            ['timestamp' => 4, 'prompt' => 'Close-up'],
        ], $payload['multi_prompt']);
    }

    public function testFalAiImageWebhookStoresPassiveSvgOutput(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="640" height="360" viewBox="0 0 640 360">'
            . '<rect width="640" height="360"/>'
            . '</svg>';
        $client = $this->createMock(FalAiClient::class);
        $client->expects(self::never())->method('sendRequest');

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->with('svg')->willReturn('outputs/recraft.svg');
        $cdn->expects(self::once())->method('write')->with(
            'outputs/recraft.svg',
            self::callback(static fn(string $contents): bool => (
                str_starts_with($contents, '<svg')
                && str_contains($contents, '<rect')
            )),
        );
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('getUrl')->with('outputs/recraft.svg')->willReturn('https://cdn.test/outputs/recraft.svg');

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->expects(self::never())->method('unallocate');

        $entity = $this->createMock(ImageEntity::class);
        $entity->method('getUser')->willReturn($this->createMock(UserEntity::class));
        $entity->method('getWorkspace')->willReturn($workspace);
        $entity->method('getMeta')->willReturnCallback(
            fn(string $key): mixed => $key === 'reserved_credit' ? new CreditCount(0) : null
        );
        $entity->method('addMeta')->willReturnSelf();
        $entity->method('getState')->willReturn(State::COMPLETED);
        $entity->method('getOutputFile')->willReturn(null);
        $entity->method('hasMeta')->willReturn(false);
        $entity->expects(self::once())->method('setOutputFile')->with(self::callback(function ($file): bool {
            return $file->getObjectKey()->value === 'outputs/recraft.svg'
                && $file->getExtension() === 'svg'
                && $file->getWidth()->value === 640
                && $file->getHeight()->value === 360;
        }));

        $processor = new ImageWebhookProcessor(
            $client,
            $this->mediaFetcher($svg, 'image/svg+xml'),
            $cdn,
            $this->createMock(CostCalculator::class),
            $this->createMock(EventDispatcherInterface::class),
        );

        $processor($entity, (object) [
            'status' => 'COMPLETED',
            'payload' => (object) [
                'images' => [
                    (object) [
                        'url' => 'https://fal.media/recraft.svg',
                        'content_type' => 'image/svg+xml',
                    ],
                ],
            ],
        ]);
    }

    public function testFalAiImageWebhookStoresSingleImageOutput(): void
    {
        $png = $this->pngFixture();

        $client = $this->createMock(FalAiClient::class);
        $client->expects(self::never())->method('sendRequest');

        $cdn = $this->createMock(CdnInterface::class);
        $cdn->method('generatePath')->with('png')->willReturn('outputs/topaz.png');
        $cdn->expects(self::once())->method('write')->with('outputs/topaz.png', $png);
        $cdn->method('getAdapterLookupKey')->willReturn('local');
        $cdn->method('getUrl')->with('outputs/topaz.png')->willReturn('https://cdn.test/outputs/topaz.png');

        $workspace = $this->createMock(WorkspaceEntity::class);
        $workspace->expects(self::never())->method('unallocate');

        $entity = $this->createMock(ImageEntity::class);
        $entity->method('getUser')->willReturn($this->createMock(UserEntity::class));
        $entity->method('getWorkspace')->willReturn($workspace);
        $entity->method('getMeta')->willReturn(null);
        $entity->method('addMeta')->willReturnSelf();
        $entity->method('getState')->willReturn(State::COMPLETED);
        $entity->method('getOutputFile')->willReturn(null);
        $entity->method('hasMeta')->willReturn(false);
        $entity->expects(self::once())->method('setOutputFile')->with(self::callback(function ($file): bool {
            return $file->getObjectKey()->value === 'outputs/topaz.png'
                && $file->getExtension() === 'png'
                && $file->getWidth()->value === 1
                && $file->getHeight()->value === 1;
        }));

        $processor = new ImageWebhookProcessor(
            $client,
            $this->mediaFetcher($png, 'image/png'),
            $cdn,
            $this->createMock(CostCalculator::class),
            $this->createMock(EventDispatcherInterface::class),
        );

        $processor($entity, (object) [
            'status' => 'COMPLETED',
            'payload' => (object) [
                'image' => (object) [
                    'url' => 'https://fal.media/topaz.png',
                    'content_type' => 'image/png',
                ],
            ],
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    private function representativeFalAiParams(array $card): array
    {
        $config = $card['config'] ?? [];
        $params = [];

        if (($config['prompt'] ?? true) !== false) {
            $params['prompt'] = 'A representative generation prompt';
        }

        foreach ($config['params'] ?? [] as $param) {
            $key = (string) ($param['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $params[$key] = $this->representativeFalAiParamValue($key, $param);
        }

        foreach ($config['json_params'] ?? [] as $param) {
            $key = (string) ($param['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $params[$key] = $this->representativeFalAiJsonParamValue($key, $param);
        }

        if (isset($config['frames'])) {
            $limit = max(1, min(2, (int) ($config['frames']['limit'] ?? 1)));
            $params['frame_urls'] = [];

            for ($i = 1; $i <= $limit; $i++) {
                $params['frame_urls'][] = sprintf('https://cdn.test/frame-%d.png', $i);
            }
        }

        foreach ($config['media_inputs'] ?? [] as $input) {
            $key = (string) ($input['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $limit = max(1, min(2, (int) ($input['limit'] ?? 1)));
            $urls = [];

            for ($i = 1; $i <= $limit; $i++) {
                $urls[] = $this->representativeFalAiMediaUrl($input, $i);
            }

            $params[$key] = $limit > 1 ? $urls : $urls[0];
        }

        return $params;
    }

    private function representativeFalAiParamValue(string $key, array $param): mixed
    {
        if (!empty($param['options'][0]) && array_key_exists('value', $param['options'][0])) {
            return $param['options'][0]['value'];
        }

        return match ($key) {
            'prompt' => 'A representative generation prompt',
            'seed' => '12345',
            'target_fps' => '30',
            'upscale_factor' => '2',
            'duration' => '5',
            default => match ((string) ($param['type'] ?? 'string')) {
                'integer' => '2',
                'number', 'float' => '0.5',
                'boolean' => 'true',
                'json', 'array', 'object', 'list' => $this->representativeFalAiJsonParamValue($key, $param),
                default => 'sample',
            },
        };
    }

    private function representativeFalAiJsonParamValue(string $key, array $param): string
    {
        $placeholder = $param['placeholder'] ?? null;
        if (is_string($placeholder) && trim($placeholder) !== '') {
            json_decode($placeholder, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $placeholder;
            }
        }

        return match ($key) {
            'loras' => '[{"path":"https://cdn.test/lora.safetensors","scale":0.8}]',
            'styles', 'moodboards' => '["editorial"]',
            'multi_prompt' => '[{"timestamp":0,"prompt":"Wide shot"},{"timestamp":4,"prompt":"Close-up"}]',
            'elements' => '[{"image_url":"https://cdn.test/element.png","text":"hero product","frontal_image_url":"https://cdn.test/front.png","reference_image_urls":["https://cdn.test/side.png"]}]',
            'custom_image_size' => '{"width":1024,"height":1024}',
            'colors' => '[{"r":255,"g":120,"b":0}]',
            'background_color' => '{"r":255,"g":255,"b":255}',
            default => '{"value":"sample"}',
        };
    }

    /**
     * @return string[]
     */
    private function representativeFalAiUploadPaths(array $card): array
    {
        $images = $card['config']['images'] ?? null;
        if (!$images) {
            return [];
        }

        $count = max(1, min(2, (int) ($images['limit'] ?? 1)));
        $paths = [];

        for ($i = 1; $i <= $count; $i++) {
            $paths[] = sprintf('input-%d.png', $i);
        }

        return $paths;
    }

    private function representativeFalAiMediaUrl(array $input, int $index): string
    {
        $field = (string) ($input['field'] ?? '');
        $key = (string) ($input['key'] ?? '');

        if ($field === 'video_url' || $key === 'video') {
            return sprintf('https://cdn.test/video-%d.mp4', $index);
        }

        if ($field === 'audio_url' || $key === 'audio') {
            return sprintf('https://cdn.test/audio-%d.mp3', $index);
        }

        return sprintf('https://cdn.test/media-%d.png', $index);
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,mixed> $payload
     */
    private function assertFalAiPayloadContainsConfiguredFields(array $card, array $params, array $payload): void
    {
        $modelKey = (string) $card['key'];
        $config = $card['config'] ?? [];

        foreach ([...($config['params'] ?? []), ...($config['json_params'] ?? [])] as $param) {
            $key = (string) ($param['key'] ?? '');
            if ($key === '' || !array_key_exists($key, $params)) {
                continue;
            }

            if (in_array($key, ['voice_mode', 'voice_source_id'], true)) {
                continue;
            }
            // A music in sections leaves out the prompt-only fields, which ElevenLabs refuses beside it (t17).
            if (isset($payload['composition_plan']) && in_array($key, ['music_length_ms', 'instrumental'], true)) {
                continue;
            }

            $field = (string) ($param['field'] ?? $key);
            if ($key === 'size') {
                $field = 'image_size';
            }

            self::assertArrayHasKey(
                $field,
                $payload,
                sprintf('%s should map configured parameter %s into payload field %s.', $modelKey, $key, $field)
            );
        }

        if (isset($config['images'])) {
            $field = (string) ($config['images']['field'] ?? (($config['images']['limit'] ?? 1) > 1 ? 'image_urls' : 'image_url'));
            self::assertArrayHasKey(
                $field,
                $payload,
                sprintf('%s should map uploaded image input into payload field %s.', $modelKey, $field)
            );
        }

        if (isset($config['frames']) && isset($params['frame_urls'])) {
            $this->assertFalAiPayloadContainsFrameFields($modelKey, $config['frames'], $payload, count($params['frame_urls']));
        }

        foreach ($config['media_inputs'] ?? [] as $input) {
            $field = (string) ($input['field'] ?? '');
            if ($field === '') {
                continue;
            }

            self::assertArrayHasKey(
                $field,
                $payload,
                sprintf('%s should map media input %s into payload field %s.', $modelKey, $input['key'] ?? $field, $field)
            );
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function assertFalAiPayloadContainsFrameFields(string $modelKey, array $frames, array $payload, int $count): void
    {
        // A reference video in the call makes the pictures references too (27/10).
        $referenceCall = isset($payload['video_urls'], $payload['image_urls']);
        if (($frames['mode'] ?? null) === 'reference' || $referenceCall) {
            $field = (string) ($frames['reference_field'] ?? 'image_urls');
            self::assertArrayHasKey($field, $payload, sprintf('%s should map reference frames into %s.', $modelKey, $field));
            return;
        }

        $firstCandidates = array_values(array_unique(array_filter([
            $frames['first_field'] ?? null,
            $frames['field'] ?? null,
            'image_url',
            'first_frame_url',
        ])));

        self::assertTrue(
            $this->payloadHasAnyKey($payload, $firstCandidates),
            sprintf('%s should map the first frame into one of: %s.', $modelKey, implode(', ', $firstCandidates))
        );

        if ($count < 2) {
            return;
        }

        $lastCandidates = array_values(array_unique(array_filter([
            $frames['last_field'] ?? null,
            'end_image_url',
            'last_frame_url',
            'tail_image_url',
        ])));

        self::assertTrue(
            $this->payloadHasAnyKey($payload, $lastCandidates),
            sprintf('%s should map the end frame into one of: %s.', $modelKey, implode(', ', $lastCandidates))
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @param string[] $keys
     */
    private function payloadHasAnyKey(array $payload, array $keys): bool
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function buildImagePayload(
        array $card,
        array $params,
        ?CdnInterface $cdn = null,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $user = null,
        bool $checkSafety = true,
    ): array {
        $client = $this->createMock(FalAiClient::class);
        $uploadNumber = 0;
        $client->method('uploadFileToCdn')->willReturnCallback(
            static function (
                string $contents,
                string $filename,
                string $contentType,
            ) use (&$uploadNumber): string {
                $uploadNumber++;
                return sprintf(
                    'https://fal.cdn.test/%d-%s',
                    $uploadNumber,
                    $filename,
                );
            },
        );

        $service = new ImageGeneratorService(
            $client,
            new Helper('example.test', '1'),
            $this->createMock(CostCalculator::class),
            $cdn ?? $this->createMock(CdnInterface::class),
            $this->createMock(ModelRegistry::class),
            $this->createMock(EntityManagerInterface::class),
            $checkSafety,
            true,
            'test-key'
        );

        $method = new ReflectionMethod($service, 'buildRequestPayload');
        $method->setAccessible(true);

        return $method->invoke(
            $service,
            $card,
            new Model($card['key']),
            $params,
            $workspace,
            $user,
        );
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function buildCompositionPayload(array $card, array $params): array
    {
        $service = new FalAiCompositionService(
            $this->createMock(FalAiClient::class),
            $this->mediaFetcher('', 'audio/mpeg'),
            $this->createMock(StreamFactoryInterface::class),
            $this->createMock(CostCalculator::class),
            $this->createMock(ModelRegistry::class),
        );

        $method = new ReflectionMethod($service, 'buildRequestPayload');
        $method->setAccessible(true);

        return $method->invoke(
            $service,
            $card,
            new Model($card['key']),
            $params
        );
    }

    /**
     * @return array{0:string,1:array<string,mixed>}
     */
    private function buildVideoPayload(
        array $card,
        array $params,
        ?CdnInterface $cdn = null,
        ?WorkspaceEntity $workspace = null,
        ?UserEntity $user = null,
        ?FalAiClient $client = null,
    ): array {
        $service = new VideoService(
            $client ?? $this->createMock(FalAiClient::class),
            new Helper('example.test', '1'),
            $this->createMock(CostCalculator::class),
            $this->createMock(ModelRegistry::class),
            $cdn ?? $this->createMock(CdnInterface::class),
            $this->createMock(EntityManagerInterface::class),
            $this->createMock(KlingVoiceService::class),
        );

        $method = new ReflectionMethod($service, 'buildRequestPayload');
        $method->setAccessible(true);

        return $method->invoke(
            $service,
            $card,
            new Model($card['key']),
            $params,
            $workspace,
            $user
        );
    }

    private function mediaFetcher(
        string $body,
        string $contentType,
    ): ProviderMediaFetcher {
        $client = new MockHttpClient(new MockResponse($body, [
            'response_headers' => ['content-type: ' . $contentType],
        ]));
        $resolver = new class implements DnsResolverInterface {
            public function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }
        };

        return new ProviderMediaFetcher(
            new PublicHttpFetcher(
                $client,
                new WebResearchUrlGuard($resolver),
            ),
            true,
        );
    }

    private function mp4Fixture(): string
    {
        return pack('N', 20)
            . 'ftyp'
            . 'isom'
            . pack('N', 0)
            . 'isom'
            . pack('N', 8)
            . 'mdat';
    }

    private function falAiCard(string $key): array
    {
        $models = $this->falAiModelsByKey('base.json');

        if (isset($models[$key])) {
            return $models[$key];
        }

        self::fail(sprintf('fal.ai model "%s" was not found in base registry.', $key));
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function falAiModelsByKey(string $file): array
    {
        $registry = $this->registryData($file);
        $models = [];

        foreach ($registry['directory'] as $service) {
            if (($service['key'] ?? null) !== 'falai') {
                continue;
            }

            foreach ($service['models'] as $model) {
                $key = (string) ($model['key'] ?? '');
                self::assertArrayNotHasKey($key, $models, sprintf('Duplicate fal.ai model key %s in %s.', $key, $file));
                $models[$key] = $model;
            }
        }

        return $models;
    }

    /**
     * @return array<string,mixed>
     */
    private function registryData(string $file): array
    {
        $path = dirname(__DIR__, 3) . '/config/registry/' . $file;
        // Product contracts belong to the shipped catalog. The local registry
        // is mutable, may contain credentials and may be encrypted with local keys.

        return json_decode(
            file_get_contents($path),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }

    /**
     * @param string[] $paths
     */
    private function cdnWithUploadedUrls(array $paths): CdnInterface
    {
        $cdn = $this->createMock(CdnInterface::class);
        $queue = $paths;

        $cdn->method('generatePath')->willReturnCallback(function () use (&$queue): string {
            return array_shift($queue) ?? 'upload.png';
        });

        $cdn->method('getUrl')->willReturnCallback(
            fn(string $path): string => 'https://cdn.test/' . $path
        );

        return $cdn;
    }

    private function cdnWithSourceFile(string $objectKey, string $contents): CdnInterface
    {
        $cdn = $this->createMock(CdnInterface::class);
        $cdn
            ->method('readStream')
            ->with($objectKey)
            ->willReturnCallback(static function () use ($contents) {
                $stream = fopen('php://temp', 'w+b');
                if (!is_resource($stream)) {
                    self::fail('Could not create an in-memory source stream.');
                }
                fwrite($stream, $contents);
                rewind($stream);

                return $stream;
            });

        return $cdn;
    }

    private function uploadedFile(string $filename): UploadedFileInterface
    {
        $contents = $this->pngFixture();

        return new UploadedFile(
            (new StreamFactory())->createStream($contents),
            strlen($contents),
            UPLOAD_ERR_OK,
            $filename,
            'image/png',
        );
    }

    private function responseWithBody(string $body): ResponseInterface
    {
        $response = new Response();
        $response->getBody()->write($body);
        $response->getBody()->rewind();

        return $response;
    }

    private function pngFixture(): string
    {
        $img = imagecreatetruecolor(1, 1);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));

        ob_start();
        imagepng($img);
        $content = ob_get_clean();
        imagedestroy($img);

        return $content;
    }
}
