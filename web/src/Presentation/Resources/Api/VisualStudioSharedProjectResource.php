<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use VisualStudio\Domain\Entities\VisualStudioProjectEntity;

/**
 * Ce qu'un lien public montre d'un canva : la forme du graphe, les titres,
 * les textes écrits par l'auteur et les médias produits. Rien d'autre.
 *
 * Liste blanche, pas liste noire : un champ que cette classe ne nomme pas
 * ne sort jamais. Les invites compilées, le modèle, le coût en crédits,
 * le journal d'exécution, les URL des fournisseurs, l'identité des
 * relecteurs et les métadonnées de l'espace de travail restent privés.
 */
class VisualStudioSharedProjectResource implements JsonSerializable
{
    private const NODE_TEXT_KEYS = [
        'title', 'role', 'kind', 'prompt', 'description', 'decisionNote',
        'outputName', 'sourceImageTitle', 'reviewNote', 'status', 'ratio',
        'aspectRatio', 'duration', 'reviewStatus',
    ];

    public function __construct(
        private VisualStudioProjectEntity $project
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $project = $this->project;
        $flow = $project->getFlow();

        return [
            'object' => 'visual_studio_project_share',
            'id' => $project->getId(),
            'title' => $project->getTitle(),
            'flow' => [
                'nodes' => array_values(array_filter(array_map(
                    fn ($node) => $this->node($node),
                    is_array($flow['nodes'] ?? null) ? $flow['nodes'] : []
                ))),
                'edges' => array_values(array_filter(array_map(
                    fn ($edge) => $this->edge($edge),
                    is_array($flow['edges'] ?? null) ? $flow['edges'] : []
                ))),
                'viewport' => $this->viewport($flow['viewport'] ?? null),
            ],
            'metadata' => [],
            'schema_version' => $project->getSchemaVersion(),
            'status' => $project->getStatus(),
            'created_at' => new DateTimeResource($project->getCreatedAt()),
            'updated_at' => new DateTimeResource($project->getUpdatedAt()),
            'read_only' => true,
        ];
    }

    private function node(mixed $node): ?array
    {
        if (!is_array($node) || !isset($node['id'])) {
            return null;
        }

        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $public = [];

        foreach (self::NODE_TEXT_KEYS as $key) {
            if (is_scalar($data[$key] ?? null)) {
                $public[$key] = $data[$key];
            }
        }

        foreach (['imageUrl', 'videoUrl'] as $key) {
            $url = $this->publicUrl($data[$key] ?? null);
            if ($url !== null) {
                $public[$key] = $url;
            }
        }

        foreach (['output', 'image', 'video'] as $key) {
            $media = $this->media($data[$key] ?? null);
            if ($media !== null) {
                $public[$key] = $media;
            }
        }

        if (is_array($data['reviewComments'] ?? null)) {
            $public['reviewComments'] = array_values(array_filter(array_map(
                fn ($comment) => $this->comment($comment),
                $data['reviewComments']
            )));
        }

        $out = [
            'id' => (string) $node['id'],
            'type' => is_string($node['type'] ?? null) ? $node['type'] : null,
            'position' => [
                'x' => (float) ($node['position']['x'] ?? 0),
                'y' => (float) ($node['position']['y'] ?? 0),
            ],
            'data' => $public,
        ];

        foreach (['width', 'height'] as $key) {
            if (is_numeric($node[$key] ?? null)) {
                $out[$key] = $node[$key];
            }
        }

        if (isset($node['parentId']) && is_scalar($node['parentId'])) {
            $out['parentId'] = (string) $node['parentId'];
        }

        return $out;
    }

    private function edge(mixed $edge): ?array
    {
        if (!is_array($edge) || !isset($edge['id'], $edge['source'], $edge['target'])) {
            return null;
        }

        $out = [
            'id' => (string) $edge['id'],
            'source' => (string) $edge['source'],
            'target' => (string) $edge['target'],
        ];

        foreach (['sourceHandle', 'targetHandle'] as $key) {
            if (is_string($edge[$key] ?? null)) {
                $out[$key] = $edge[$key];
            }
        }

        return $out;
    }

    private function viewport(mixed $viewport): array
    {
        return [
            'x' => (float) ($viewport['x'] ?? 40),
            'y' => (float) ($viewport['y'] ?? 40),
            'zoom' => (float) ($viewport['zoom'] ?? 0.72),
        ];
    }

    /** Un média produit : ses fichiers, jamais ses paramètres ni son coût. */
    private function media(mixed $resource): ?array
    {
        if (!is_array($resource)) {
            return null;
        }

        $out = [];

        if (is_string($resource['object'] ?? null)) {
            $out['type'] = $resource['object'];
        }

        foreach (['output_file', 'cover_image'] as $key) {
            $file = $resource[$key] ?? null;
            $url = $this->publicUrl(is_array($file) ? ($file['url'] ?? null) : $file);

            if ($url === null) {
                continue;
            }

            $out[$key] = ['url' => $url];
            foreach (['width', 'height'] as $dim) {
                if (is_numeric($file[$dim] ?? null)) {
                    $out[$key][$dim] = $file[$dim];
                }
            }
        }

        // Compatibilité avec les anciens formats (`url`, `poster`).
        if (!isset($out['output_file'])) {
            $url = $this->publicUrl($resource['url'] ?? null);
            if ($url !== null) {
                $out['output_file'] = ['url' => $url];
            }
        }

        return isset($out['output_file']) ? $out : null;
    }

    private function comment(mixed $comment): ?array
    {
        if (!is_array($comment)) {
            return null;
        }

        $body = trim((string) ($comment['body'] ?? $comment['comment'] ?? ''));
        if ($body === '') {
            return null;
        }

        return [
            'id' => (string) ($comment['id'] ?? ''),
            'author' => trim((string) ($comment['author'] ?? '')),
            'body' => $body,
        ];
    }

    /** Seules les adresses de fichiers servies publiquement sortent. */
    private function publicUrl(mixed $url): ?string
    {
        if (!is_string($url) || $url === '') {
            return null;
        }

        if (str_starts_with($url, '/app/') || str_starts_with($url, '/api/')) {
            return null;
        }

        if (!preg_match('~^(https?:)?//|^/~', $url)) {
            return null;
        }

        return $url;
    }
}
