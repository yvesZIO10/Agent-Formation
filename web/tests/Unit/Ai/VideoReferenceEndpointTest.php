<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\FalAi\VideoService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Exigence 3 — un modèle donne accès à tout ce qu'il sait faire.
 *
 * Les cartes Seedance 2.0 acceptent neuf références sur leur endpoint dédié.
 * Le studio ne les plafonne plus à deux selon l'onglet, donc le serveur doit
 * choisir l'endpoint d'après ce que l'utilisateur a réellement joint : au-delà
 * de ce qu'une image de départ et une image de fin peuvent porter, c'est
 * l'endpoint références, même quand l'invite ne les nomme pas.
 */
final class VideoReferenceEndpointTest extends TestCase
{
    private const SEEDANCE_FRAMES = [
        'endpoint' => '/bytedance/seedance-2.0/image-to-video',
        'endpoint_reference' => '/bytedance/seedance-2.0/reference-to-video',
        'reference_mode' => 'image_urls',
        'reference_tag' => 'Image',
        'reference_auto' => true,
        'limit' => 9,
    ];

    private function resolve(array $params, array $framesConfig = self::SEEDANCE_FRAMES): string
    {
        $method = new ReflectionMethod(VideoService::class, 'resolveFrameType');
        $method->setAccessible(true);

        /** @var VideoService $service */
        $service = (new \ReflectionClass(VideoService::class))->newInstanceWithoutConstructor();

        return $method->invoke($service, $params, $framesConfig);
    }

    public function testStartAndEndFrameStayOnTheStartEndEndpoint(): void
    {
        $this->assertSame('auto', $this->resolve([
            'prompt' => 'un phare dans la tempête',
            'frame_urls' => ['https://cdn.test/a.png', 'https://cdn.test/b.png'],
        ]));
    }

    public function testMoreFramesThanAStartAndAnEndGoToTheReferenceEndpoint(): void
    {
        $this->assertSame('reference', $this->resolve([
            'prompt' => 'un phare dans la tempête',
            'frame_urls' => [
                'https://cdn.test/a.png',
                'https://cdn.test/b.png',
                'https://cdn.test/c.png',
            ],
        ]));
    }

    public function testAnInviteNamingThemIsEnoughWhateverTheirNumber(): void
    {
        $this->assertSame('reference', $this->resolve([
            'prompt' => 'le personnage de @image1 sur la plage',
            'frame_urls' => ['https://cdn.test/a.png'],
        ]));
    }

    public function testAnExplicitChoiceIsNeverOverridden(): void
    {
        $this->assertSame('start_end', $this->resolve([
            'frame_type' => 'start_end',
            'prompt' => 'le personnage de @image1 sur la plage',
            'frame_urls' => ['a', 'b', 'c'],
        ]));
    }

    public function testACardWithoutAReferenceEndpointNeverSwitches(): void
    {
        $this->assertSame('auto', $this->resolve(
            ['prompt' => 'un phare', 'frame_urls' => ['a', 'b', 'c']],
            ['endpoint' => '/x', 'limit' => 9],
        ));
    }

    public function testNoFrameLeavesTheCardOnItsDefaultEndpoint(): void
    {
        $this->assertSame('auto', $this->resolve(['prompt' => 'un phare dans la tempête']));
    }
}
