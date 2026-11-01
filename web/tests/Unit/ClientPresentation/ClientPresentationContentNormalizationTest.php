<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\ClientPresentations\ClientPresentationsApi;

final class ClientPresentationContentNormalizationTest extends TestCase
{
    public function testNormalizesMalformedListBlocksForEditorJsListTool(): void
    {
        $content = $this->api()->normalize([
            'time' => 123,
            'version' => '2.30.0',
            'blocks' => [
                [
                    'id' => 'bad-list',
                    'type' => 'list',
                    'data' => [
                        'style' => 'bullet',
                        'meta' => [],
                        'items' => [
                            [
                                'content' => 'Objectif principal',
                                'meta' => [],
                            ],
                            [
                                'text' => 'Livrable prioritaire',
                                'items' => [
                                    'Sous-point',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        self::assertSame('unordered', $content['blocks'][0]['data']['style']);
        self::assertEquals(new \stdClass(), $content['blocks'][0]['data']['meta']);
        self::assertSame('Objectif principal', $content['blocks'][0]['data']['items'][0]['content']);
        self::assertEquals(new \stdClass(), $content['blocks'][0]['data']['items'][0]['meta']);
        self::assertSame([], $content['blocks'][0]['data']['items'][0]['items']);
        self::assertSame('Livrable prioritaire', $content['blocks'][0]['data']['items'][1]['content']);
        self::assertSame('Sous-point', $content['blocks'][0]['data']['items'][1]['items'][0]['content']);
        self::assertSame([], $content['blocks'][0]['data']['items'][1]['items'][0]['items']);
        self::assertEquals(new \stdClass(), $content['blocks'][0]['data']['items'][1]['items'][0]['meta']);
    }

    public function testConvertsLegacyChecklistBlocksToListBlocks(): void
    {
        $content = $this->api()->normalize([
            'blocks' => [
                [
                    'id' => 'legacy-checklist',
                    'type' => 'checklist',
                    'data' => [
                        'items' => [
                            [
                                'text' => 'Valider la proposition',
                                'checked' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        self::assertSame('list', $content['blocks'][0]['type']);
        self::assertSame('checklist', $content['blocks'][0]['data']['style']);
        self::assertSame('Valider la proposition', $content['blocks'][0]['data']['items'][0]['content']);
        self::assertSame(['checked' => true], $content['blocks'][0]['data']['items'][0]['meta']);
        self::assertSame([], $content['blocks'][0]['data']['items'][0]['items']);
    }

    private function api(): object
    {
        return new class extends ClientPresentationsApi {
            public function normalize(mixed $value): array
            {
                return $this->normalizeContent($value);
            }
        };
    }
}
