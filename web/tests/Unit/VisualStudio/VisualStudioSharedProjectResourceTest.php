<?php

declare(strict_types=1);

namespace Tests\Unit\VisualStudio;

use PHPUnit\Framework\TestCase;
use Presentation\Resources\Api\VisualStudioSharedProjectResource;
use Tests\Support\Fixtures;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

/**
 * La projection publique est une liste blanche : ce qu'elle ne nomme pas
 * ne sort jamais, quel que soit ce que le frontend a stocké dans le nœud.
 */
final class VisualStudioSharedProjectResourceTest extends TestCase
{
    private function project(): VisualStudioProjectEntity
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $project = new VisualStudioProjectEntity($workspace, $user, 'Public Canvas', [
            'nodes' => [[
                'id' => 'node-1',
                'type' => 'mediaNode',
                'position' => ['x' => 12, 'y' => 34],
                'width' => 320,
                'data' => [
                    'title' => 'Visuel héros',
                    'role' => 'imageGeneration',
                    'prompt' => 'Safe public content',
                    'assistant_id' => 'private-assistant',
                    'internal_href' => '/app/assistants/private-assistant',
                    'error' => 'Provider said no',
                    'output' => [
                        'object' => 'image',
                        'model' => 'fal-ai/secret-model',
                        'cost' => 55.5,
                        'params' => ['prompt' => 'compiled secret prompt'],
                        'meta' => ['provider_output_url' => 'https://fal.run/private/raw.png'],
                        'user' => ['id' => 'user-1', 'first_name' => 'Yves'],
                        'output_file' => ['url' => 'https://cdn.example/public.png', 'width' => 1024, 'height' => 1024],
                    ],
                    'runs' => [['prompt' => 'old secret prompt', 'cost' => 12]],
                    'reviewComments' => [[
                        'id' => 'c1',
                        'author' => 'Flo Diallo',
                        'authorId' => 'user-2',
                        'authorAvatar' => 'https://cdn.example/avatars/user-2.png',
                        'body' => 'Plus de lumière.',
                    ]],
                ],
            ]],
            'edges' => [['id' => 'e1', 'source' => 'node-1', 'target' => 'node-1', 'data' => ['secret' => 1]]],
            'runLog' => [['message' => 'ran secret prompt']],
        ]);
        $project->setMetadata([
            'work_folder_id' => 'private-folder',
            'work_folder_name' => 'Private client',
            'read_only_share' => ['enabled' => true, 'token' => 'secret-token'],
            'visual_studio_run_log' => [['message' => 'secret log']],
        ]);

        return $project;
    }

    public function testOnlyWhitelistedFieldsLeave(): void
    {
        $resource = (new VisualStudioSharedProjectResource($this->project()))->jsonSerialize();
        $encoded = json_encode($resource, JSON_THROW_ON_ERROR);

        foreach ([
            'private-assistant', 'private-folder', 'Private client', 'secret-token', 'secret log',
            'fal-ai/secret-model', '55.5', 'compiled secret prompt', 'fal.run', 'user-1', 'Yves',
            'old secret prompt', 'user-2', 'avatars', 'Provider said no', 'ran secret prompt', '"secret"',
            '/app/', '/api/',
        ] as $private) {
            self::assertStringNotContainsString($private, $encoded, "« {$private} » ne doit pas sortir.");
        }

        $node = $resource['flow']['nodes'][0];
        self::assertSame('Safe public content', $node['data']['prompt']);
        self::assertSame('Visuel héros', $node['data']['title']);
        self::assertSame(320, $node['width']);
        self::assertSame('https://cdn.example/public.png', $node['data']['output']['output_file']['url']);
        self::assertSame('image', $node['data']['output']['type']);
        self::assertSame([['id' => 'c1', 'author' => 'Flo Diallo', 'body' => 'Plus de lumière.']], $node['data']['reviewComments']);
        self::assertSame(['id' => 'e1', 'source' => 'node-1', 'target' => 'node-1'], $resource['flow']['edges'][0]);
        self::assertSame([], $resource['metadata']);
    }
}
