<?php
use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

$app = require 'bootstrap/app.php';
$ws = new Id(getenv('QA_WORKSPACE') ?: throw new RuntimeException('QA_WORKSPACE requis'));
$em = $app->get(EntityManagerInterface::class);
$em->getConnection()->executeStatement('START TRANSACTION READ ONLY');
$app->get(WorkspaceScope::class)->within($ws, function () use ($app, $ws, $em) {
    $store = $app->get(MediaStore::class);
    $player = $app->get(MediaPlayback::class);
    $assets = $em->getRepository(MediaAssetEntity::class)->findBy(
        ['status' => 'ready', 'reviewStatus' => null], ['createdAt' => 'DESC', 'id.value' => 'DESC']
    );
    echo "rang;ms;chapitres;commentes;vtt;variantes;segments;mp4;guide_pdf;slides_pdf;images;clips;objets;alertes\n";
    foreach ($assets as $i => $asset) {
        if (!$asset->getWorkspace()->getId()->equals($ws)) {
            throw new LogicException('Espace inattendu');
        }
        $prefix = $asset->prefix() . 'hls/';
        $out = $asset->getOutput();
        $docs = $asset->getPresentation()['documents'] ?? [];
        $issues = [];
        $objects = [];
        $segments = 0;
        $variants = $out['renditions'] ?? [];
        if (!$variants) {
            $issues[] = 'sans variante';
        }
        foreach ($variants as $r) {
            $name = $r['playlist'];
            if (basename($name) !== $name) {
                $issues[] = 'nom invalide';
                continue;
            }
            try {
                $playlist = $store->read($prefix . $name);
                preg_match_all('/^#EXTINF:([0-9.]+)/m', $playlist, $durations);
                if (abs(array_sum($durations[1]) * 1000 - $asset->getDurationMs()) > 500) {
                    $issues[] = 'durée HLS';
                }
                $count = 0;
                foreach (preg_split('/\R/', $playlist) as $line) {
                    $line = trim($line);
                    if ($line !== '' && !str_starts_with($line, '#')) {
                        $objects[$line] = 'segment';
                        $count++;
                    }
                }
                if (!$count || $count !== count($durations[1])) {
                    $issues[] = 'liste incomplète';
                }
                $segments += $count;
            } catch (Throwable $e) {
                $issues[] = 'playlist illisible';
            }
        }
        foreach (['mp4' => $out['mp4'] ?? null] + $docs + ['guide' => $out['guide'] ?? []] as $type => $files) {
            foreach ((array) $files as $file) {
                if (is_string($file)) {
                    $objects[$file] = $type;
                }
            }
        }
        foreach ($objects as $name => $kind) {
            if (basename($name) !== $name || !($store->size($prefix . $name) > 0)) {
                $issues[] = 'indisponible ' . $kind;
            }
        }
        $chapters = $player->chapters($asset);
        $end = 0;
        foreach ($chapters as $c) {
            if ($c['end_ms'] <= $c['start_ms'] || abs($c['start_ms'] - $end) > 500) {
                $issues[] = 'rupture chapitres';
            }
            $end = $c['end_ms'];
        }
        if (abs($end - $asset->getDurationMs()) > 500) {
            $issues[] = 'fin des chapitres';
        }
        echo implode(';', [
            $i + 1, $asset->getDurationMs(), count($chapters),
            count(array_filter(array_column($chapters, 'comment'))),
            substr_count($player->subtitles($asset), ' --> '), count($variants), $segments,
            (int) is_string($out['mp4'] ?? null), (int) isset($docs['guide_pdf']), (int) isset($docs['slides_pdf']),
            count($docs['steps_png'] ?? []), count($docs['clips_mp4'] ?? []), count($objects),
            implode(', ', array_unique($issues)),
        ]) . "\n";
    }
});
$em->getConnection()->executeStatement('ROLLBACK');
