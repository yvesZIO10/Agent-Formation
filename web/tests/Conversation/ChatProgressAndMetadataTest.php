<?php

declare(strict_types=1);

namespace Tests\Conversation;

use Conversation\Application\Tools\UpdateProgressTool;
use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\ConversationResource;

final class ChatProgressAndMetadataTest extends TestCase
{
    public function testUpdateProgressSanitizesStepsAndFocus(): void
    {
        $clean = UpdateProgressTool::sanitize([
            'focus' => '   Génération des 3 plans vidéo réalistes  ',
            'steps' => [
                ['title' => 'Analyser le brief', 'status' => 'done'],
                ['title' => 'Générer les plans vidéo', 'status' => 'in_progress'],
                ['title' => 'Assembler le film', 'status' => 'invalid_status'],
                ['title' => '   ', 'status' => 'pending'],
            ],
        ]);

        self::assertSame('Génération des 3 plans vidéo réalistes', $clean['focus']);
        self::assertCount(3, $clean['steps']);
        self::assertSame('done', $clean['steps'][0]['status']);
        self::assertSame('in_progress', $clean['steps'][1]['status']);
        self::assertSame('pending', $clean['steps'][2]['status']);
    }

    public function testExtractMetadataExtractsThinkingCitationsServerToolsAndCompaction(): void
    {
        $blocks = [
            ['type' => 'compaction', 'content' => 'Résumé'],
            ['type' => 'thinking', 'thinking' => 'Étape 1 : analyser les normes.'],
            [
                'type' => 'server_tool_use',
                'id' => 'srv_1',
                'name' => 'web_search',
                'input' => ['query' => 'normes sécurité entrepôt INRS'],
            ],
            [
                'type' => 'web_search_tool_result',
                'tool_use_id' => 'srv_1',
                'content' => [
                    ['type' => 'web_search_result', 'title' => 'INRS Entrepôts', 'url' => 'https://www.inrs.fr/risques/entrepots.html'],
                ],
            ],
            [
                'type' => 'text',
                'text' => 'Voici les normes applicables.',
                'citations' => [
                    ['url' => 'https://www.inrs.fr/risques/entrepots.html', 'title' => 'INRS Entrepôts', 'cited_text' => 'Port des EPI obligatoire'],
                    ['url' => 'javascript:alert(1)', 'title' => 'XSS'],
                ],
            ],
        ];

        $meta = ConversationResource::extractMetadata($blocks);

        self::assertTrue($meta['compacted']);
        self::assertSame('Étape 1 : analyser les normes.', $meta['thinking']);
        self::assertCount(1, $meta['citations']);
        self::assertSame('inrs.fr', $meta['citations'][0]['domain']);
        self::assertSame('INRS Entrepôts', $meta['citations'][0]['title']);
        self::assertCount(1, $meta['server_tools']);
        self::assertSame('web_search', $meta['server_tools'][0]['name']);
        self::assertSame(1, $meta['server_tools'][0]['result']['count']);
    }
}
