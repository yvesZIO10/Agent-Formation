<?php

declare(strict_types=1);

// CLI fixture used only by the local, isolated Atlas playback test. Its output
// is a short-lived signed playlist, never a file, a trace or a public endpoint.
use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

if (PHP_SAPI !== 'cli' || getenv('ATLAS_PLAYBACK_MODE') !== 'soak') {
    exit(1);
}
$app = require 'bootstrap/app.php';
$ws = new Id(getenv('QA_WORKSPACE') ?: throw new LogicException('QA_WORKSPACE'));
$id = new Id(getenv('ATLAS_FILM') ?: throw new LogicException('ATLAS_FILM'));
$em = $app->get(EntityManagerInterface::class);
$em->getConnection()->executeStatement('START TRANSACTION READ ONLY');
$app->get(WorkspaceScope::class)->within($ws, function () use ($app, $ws, $em, $id): void {
    $media = $em->find(MediaAssetEntity::class, $id);
    if (!$media || !$media->getWorkspace()->getId()->equals($ws) || $media->getStatus() !== MediaAssetEntity::READY
        || $media->isCandidate() || (!$media->isFilm() && !($media->isIngested()
            && ($media->getNarration()['video_vision']['caption_source'] ?? '') === 'studio'))) {
        throw new LogicException('Film ou réimport de recette absent');
    }
    $playback = $app->get(MediaPlayback::class);
    $tracks = [];
    foreach ($media->getOutput()['renditions'] as $r) {
        $variant = basename($r['playlist'], '.m3u8');
        $tracks[$variant] = $playback->rendition($media, $variant, '/atlas-stream/key');
    }
    echo json_encode([
        'main' => $playback->master($media),
        'tracks' => $tracks,
        'key' => base64_encode($playback->key($media)),
        'subtitles' => $playback->subtitles($media),
        'ttl' => MediaPlayback::LINK_SECONDS,
    ], JSON_THROW_ON_ERROR);
});
