<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaJobs;
use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\Tools\Draft2dVideoTool;
use Conversation\Application\Tools\Render2dVideoTool;
use Conversation\Domain\Entities\ConversationEntity;
use RuntimeException;

/**
 * PR 3 (HyperFrames 2D) : brouillon de leçon 2D, aperçus d'images clés,
 * validation par clic (CONFIRMED) et file de rendu complet + HLS.
 */
final class HyperFramesTest extends AgentTestCase
{
    public function testRender2dVideoRequiresConfirmationClick(): void
    {
        self::assertContains('render_2d_video', ConversationToolbox::CONFIRMED);
    }

    public function testValidateHtmlRejectsExternalResources(): void
    {
        $valid = '<div data-composition-id="main" data-duration="5"><script src="vendor/anime.min.js"></script></div>';
        Draft2dVideoTool::validateHtml($valid);

        $this->expectException(RuntimeException::class);
        Draft2dVideoTool::validateHtml('<div data-composition-id="main" data-duration="5"><script src="https://cdn.example.com/x.js"></script></div>');
    }

    public function testDraft2dPreviewAndRenderQueue(): void
    {
        $em = $this->service(\Doctrine\ORM\EntityManagerInterface::class);
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Leçon TVA');
        $em->persist($conversation);
        $em->flush();

        /** @var Draft2dVideoTool $draft */
        $draft = $this->service(Draft2dVideoTool::class);
        $html = '<!DOCTYPE html><html><head><script src="vendor/anime.min.js"></script></head>'
            . '<body><div id="root" data-composition-id="main" data-start="0" data-duration="6" data-width="1920" data-height="1080"></div></body></html>';
        $res = $draft->call($conversation, $this->c->owner, [
            'title' => 'Comprendre la TVA en 3 règles',
            'html' => $html,
            'scenes' => [
                ['title' => 'Introduction', 'duration_seconds' => 3, 'voice_text' => 'Bienvenue dans cette leçon.'],
                ['title' => 'Règle 1', 'duration_seconds' => 3, 'voice_text' => 'La TVA collectée se déclare chaque mois.'],
            ],
        ]);
        self::assertTrue($res['drafted']);
        self::assertSame(2, $res['scenes']);

        $request = $conversation->getTrainingRequest();
        self::assertNotNull($request);
        self::assertSame(TrainingSoftware::ANIMATION_2D, $request->getSoftware());

        /** @var MediaJobs $jobs */
        $jobs = $this->service(MediaJobs::class);
        $previewJob = $jobs->next();
        self::assertNotNull($previewJob);
        self::assertSame('preview_2d', $previewJob['kind']);
        self::assertSame($html, $previewJob['html']);

        /** @var Render2dVideoTool $renderTool */
        $renderTool = $this->service(Render2dVideoTool::class);
        $renderRes = $renderTool->call($conversation, $this->c->owner, ['summary' => 'Leçon 2D TVA']);
        self::assertTrue($renderRes['rendering']);

        $asset = $this->service(MediaPlayback::class)->ofRequest($request);
        self::assertInstanceOf(MediaAssetEntity::class, $asset);
        self::assertTrue($asset->is2d());
        self::assertSame(MediaAssetEntity::PROCESSING, $asset->getStatus());
    }
}
