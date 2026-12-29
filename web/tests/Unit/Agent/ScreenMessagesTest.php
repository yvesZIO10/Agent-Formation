<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Infrastructure\ScreenMessages;
use PHPUnit\Framework\TestCase;
use stdClass;

/** The words of the desktop agent, for the models that are not Claude, and back. */
final class ScreenMessagesTest extends TestCase
{
    public function testTheGesturesBecomePlainToolsAndThePositionsOfGeminiPixels(): void
    {
        $screen = new ScreenMessages('openrouter', '~google/gemini-neon-latest');
        $sent = $screen->request($this->asked());

        $names = array_column($sent->tools, 'name');
        self::assertContains('left_click', $names);
        self::assertContains('se_connecter', $names);
        self::assertNotContains('hold_key', $names);
        self::assertStringContainsString('grille de 0 à 1000', $sent->system);
        self::assertSame([500, 250], $sent->messages[1]->content[0]->input->coordinate, 'what it said, on its own grid again');
        self::assertObjectNotHasProperty('toolset_name', $sent->messages[2]->content[0]);
        self::assertObjectNotHasProperty('cache_control', $sent);
        self::assertSame('deny', $sent->provider->data_collection);

        $answer = json_decode($screen->answer((string) json_encode(['content' => [
            ['type' => 'tool_use', 'id' => 'b', 'name' => 'left_click', 'input' => ['coordinate' => [250.4, 1000]]],
        ], 'stop_reason' => 'tool_use'])));
        self::assertSame([50, 99], $answer->content[0]->input->coordinate, 'whole pixels, within the screen');
    }

    public function testAPlaceAskedInWordsComesBackInPixelsAndBare(): void
    {
        $asked = $this->asked();
        $asked->output_config = json_decode('{"format":{"type":"json_schema","schema":{"properties":{"x":{"type":"integer"},"y":{"type":"integer"}}}}}');
        $screen = new ScreenMessages('openrouter', '~google/gemini-neon-latest');
        $screen->request($asked);
        $answer = json_decode($screen->answer((string) json_encode(['content' => [['type' => 'text', 'text' => "```json\n{\"x\":500,\"y\":500,\"raison\":\"là\"}\n```"]]])));

        self::assertSame(['x' => 100, 'y' => 50, 'raison' => 'là'], json_decode($answer->content[0]->text, true));
    }

    public function testOpenAiKeepsItsPixelsAndReadsTheScreenWhole(): void
    {
        $screen = new ScreenMessages('openai', 'gpt-6.1-terra');
        $sent = $screen->request($this->asked());

        self::assertSame([100, 25], $sent->messages[1]->content[0]->input->coordinate);
        self::assertSame('original', $sent->messages[2]->content[0]->content[0]->detail);
        self::assertStringNotContainsString('grille', $sent->system);
    }

    /** A screen of 200 by 100, one click already made. */
    private function asked(): stdClass
    {
        $image = imagecreatetruecolor(200, 100);
        ob_start();
        imagepng($image);
        $picture = ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => base64_encode((string) ob_get_clean())]];

        return json_decode((string) json_encode([
            'model' => 'x', 'system' => 'Tu pilotes.', 'cache_control' => ['type' => 'ephemeral'],
            'tools' => [['type' => 'computer_toolset_20260801', 'configs' => ['hold_key' => ['enabled' => false]]], ['name' => 'se_connecter', 'input_schema' => ['type' => 'object']]],
            'messages' => [
                ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Clique.'], $picture]],
                ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 'a', 'name' => 'left_click', 'input' => ['coordinate' => [100, 25]]]]],
                ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 'a', 'toolset_name' => 'computer', 'content' => [$picture]]]],
            ],
        ]));
    }
}
