<?php
/**
 * Sonde du contrat Vision → montage. Lecture seule, sans exporter de texte, de lien ni de piste.
 * Exécuter dans le conteneur web avec QA_WORKSPACE et QA_MEDIA.
 */
use Agent\Application\Narrations;
use Agent\Domain\Entities\MediaAssetEntity;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

$app = require 'bootstrap/app.php';
$ws = new Id(getenv('QA_WORKSPACE') ?: throw new RuntimeException('QA_WORKSPACE requis'));
$mid = new Id(getenv('QA_MEDIA') ?: throw new RuntimeException('QA_MEDIA requis'));
$em = $app->get(EntityManagerInterface::class);
$db = $em->getConnection();
$db->executeStatement('START TRANSACTION READ ONLY');
$passed = false;
try {
    $app->get(WorkspaceScope::class)->within($ws, function () use ($ws, $mid, $em, &$passed) {
        $asset = $em->find(MediaAssetEntity::class, $mid);
        if (!$asset || !$asset->getWorkspace()->getId()->equals($ws) || !$asset->isIngested()) {
            throw new RuntimeException('Média importé introuvable dans cet espace');
        }
        $n = $asset->getNarration() ?? [];
        $vision = $n['video_vision'] ?? [];
        $translation = [
            'keep_original' => Narrations::AUDIO_KEEP_ORIGINAL,
            'voiceover_only' => Narrations::AUDIO_REPLACE,
            'duck_with_cues' => Narrations::AUDIO_DUCK,
        ];
        $recommendation = $vision['recommended_audio_mode'] ?? null;
        $override = $n['edits']['audio_mode'] ?? null;
        $expected = in_array($override, Narrations::AUDIO_MODES, true)
            ? $override
            : ($translation[$recommendation] ?? (in_array($recommendation, Narrations::AUDIO_MODES, true) ? $recommendation : null));
        $resolved = Narrations::audioMode($asset);
        $parts = array_filter($n['placements'] ?? [], static fn(array $part): bool => ($part['part'] ?? '') === 'step');
        $kept = $vision['keep_original_audio_steps'] ?? [];
        $overlaps = array_values(array_intersect(array_column($parts, 'step'), $kept));
        $passed = $expected === $resolved && !($expected === Narrations::AUDIO_KEEP_ORIGINAL && $parts !== []);
        echo json_encode([
            'analyse' => $recommendation, 'choix_manuel' => $override, 'attendu' => $expected,
            'effectif' => $resolved, 'etapes_avec_voix_et_source_conservee' => $overlaps,
            'contrat' => $passed ? 'OK' : 'ECHEC',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), "\n";
    });
} finally {
    $db->executeStatement('ROLLBACK');
}
exit($passed ? 0 : 1);
