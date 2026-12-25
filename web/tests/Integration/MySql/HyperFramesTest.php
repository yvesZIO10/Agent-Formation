<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaJobs;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The 2D lessons made before the film studio replaced their engine (03/12/2026): nothing makes new ones, but those
 * that exist are previewed and mounted again after a retouch, and their conversations still open.
 */
final class HyperFramesTest extends AgentTestCase
{
    /** The tools of the former engine, as old conversations name them. */
    private const FORMER = ['search_style_references', 'prepare_voiceover', 'draft_2d_scene', 'draft_2d_video', 'render_2d_video'];

    public function testAnOldLessonIsPreviewedThenMountedAgain(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $request = new TrainingRequestEntity($this->c->workspace, $this->c->owner, 'Comprendre la TVA', TrainingSoftware::ANIMATION_2D);
        $lesson = MediaAssetEntity::for2d($request, 6000, [
            ['step' => 1, 'start_ms' => 0, 'end_ms' => 3000],
            ['step' => 2, 'start_ms' => 3000, 'end_ms' => 6000],
        ]);
        $html = '<div data-composition-id="main" data-duration="6"></div>';
        $lesson->narrate(['composition' => ['html' => $html, 'fps' => 30, 'duration_ms' => 6000, 'scenes' => [
            ['step' => 1, 'duration_ms' => 3000],
            ['step' => 2, 'duration_ms' => 3000],
        ]]]);
        $lesson->ready(['montage' => 1], '', 6000);
        $lesson->queueRetouch();
        $em->persist($request);
        $em->persist($lesson);
        $em->flush();
        $jobs = $this->service(MediaJobs::class);

        $preview = $jobs->next();
        self::assertSame('preview_2d', $preview['kind'] ?? null);
        self::assertSame($html, $preview['html']);
        self::assertCount(2, $preview['snapshots_s']);

        $lesson->retouched(1, ['frames' => []]);
        $lesson->queueMontage();
        $em->flush();
        $mounted = $jobs->next();
        self::assertSame('render_2d', $mounted['kind'] ?? null);
        self::assertSame('m2_', $mounted['prefix']);
        self::assertSame(6000, $mounted['duration_ms']);
    }

    public function testAnOldConversationStillShowsTheCallsOfTheFormerEngine(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $conversation = new ConversationEntity($this->c->workspace, $this->c->owner, 'Leçon TVA');
        $em->persist($conversation);
        $blocks = [];
        foreach (self::FORMER as $i => $name) {
            $blocks[] = ['type' => 'tool_use', 'id' => "toolu_$i", 'name' => $name, 'input' => ['title' => 'Leçon TVA']];
        }
        $message = new ConversationMessageEntity($conversation, 1, MessageRole::ASSISTANT, $blocks);
        $em->persist($message);
        foreach (self::FORMER as $i => $name) {
            $call = new ConversationToolCallEntity($message, "toolu_$i", $name, ['title' => 'Leçon TVA'], $name === 'render_2d_video');
            $em->persist($call);
        }
        $em->flush();

        $response = $this->request('GET', "/api/workspaces/{$this->c->id()}/conversations/{$conversation->getId()}", $this->c->owner);
        self::assertSame(200, $response->getStatusCode());
        $shown = (string) $response->getBody();
        foreach (self::FORMER as $name) {
            self::assertStringContainsString("\"$name\"", $shown);
        }

        // A card never answered before the engine left: the click is refused in the thread, nothing breaks.
        [$result, $failed] = $this->service(ConversationToolbox::class)->call('render_2d_video', $conversation, $this->c->owner, []);
        self::assertTrue($failed);
        self::assertArrayHasKey('error', $result);
    }
}
