<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Entities\MessageEntity;
use Ai\Domain\ValueObjects\{Content, Model};
use Ai\Infrastructure\Services\StudioBrief;
use Billing\Domain\ValueObjects\CreditCount;
use PHPUnit\Framework\TestCase;
use Tests\Support\Fixtures;

/** Le mode Image ou Vidéo du chat : des réglages nettoyés, appliqués comme le Studio. */
final class StudioBriefTest extends TestCase
{
    public function testTheBriefKeepsOnlyWhatTheStudioSendsAndComposesTheSamePrompt(): void
    {
        $brief = StudioBrief::fromArray(['kind' => 'video', 'model' => 'fal-ai/kling', 'style' => '#wax', 'style_template' => 'vibrant wax print patterns',
            'params' => ['duration' => '5', 'aspect_ratio' => '9:16', 'prompt' => 'volé', 'frames' => ['x'], 'media_video' => ['y'], 'Bad Key' => 1, 'nested' => [['a' => 1]]],
            'cinema' => ['camera' => 'dolly', 'focal' => '35', 'lens' => 'standard', 'unknown' => 'x', 'paletteColors' => ['#1B1464', 'rouge']],
            'negative_prompt' => 'texte, logo']);

        self::assertSame(['duration' => '5', 'aspect_ratio' => '9:16'], $brief->params);
        self::assertSame(['camera' => 'dolly', 'focal' => '35', 'paletteColors' => ['#1B1464']], $brief->cinema);
        self::assertSame('Un serveur pose une tasse. vibrant wax print patterns. Cinematic: slow dolly tracking shot, 35mm lens.', $brief->prompt('Un serveur pose une tasse'));
        self::assertStringContainsString('model « fal-ai/kling », params {"duration":"5","aspect_ratio":"9:16"}, style « #wax »', $brief->forAgent());
        self::assertSame($brief->toArray(), StudioBrief::fromArray($brief->toArray())->toArray(), 'relu d’un message, le brief ne change pas');

        self::assertNull(StudioBrief::fromArray(['kind' => 'music', 'model' => 'x']));
        self::assertNull(StudioBrief::fromArray(['kind' => 'image']));
    }

    public function testTheToolFindsTheBriefOfThePersonsLastMessageForItsKind(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $conversation = Fixtures::conversation($workspace, $user);
        $first = MessageEntity::userMessage($conversation, new Content('avant'), $user, new Model('chat'), new CreditCount(0));
        $first->addMeta('studio_brief', ['kind' => 'image', 'model' => 'ancien']);
        $last = MessageEntity::userMessage($conversation, new Content('maintenant'), $user, new Model('chat'), new CreditCount(0));
        $last->addMeta('studio_brief', ['kind' => 'image', 'model' => 'fal-ai/nano-banana-pro']);

        self::assertSame('fal-ai/nano-banana-pro', StudioBrief::ofConversation($conversation, 'image')?->model);
        self::assertNull(StudioBrief::ofConversation($conversation, 'video'));
    }
}
