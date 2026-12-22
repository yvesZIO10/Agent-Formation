<?php

declare(strict_types=1);

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Jwt\UserJwt;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

if (PHP_SAPI !== 'cli' || getenv('DB_NAME') !== 'demobox_load' || getenv('DB_HOST') !== 'db') {
    throw new LogicException('Base de recette attendue.');
}

require 'bootstrap/autoload.php';
$app = require 'bootstrap/app.php';
$em = $app->get(EntityManagerInterface::class);
$app->get(WorkspaceScope::class)->disable();
$workspace = $em->getRepository(WorkspaceEntity::class)->findOneBy(['name.value' => 'Autre société de recette']);
$author = $em->getRepository(UserEntity::class)->findOneBy(['email.value' => 'charge-separate@demobox-load.test']);
if (!$workspace instanceof WorkspaceEntity || !$author instanceof UserEntity) {
    throw new LogicException('Préparer les données de charge en premier.');
}

if (getenv('CHARGE_MEDIA_STEP') === 'submit') {
    $source = '/tmp/demobox-charge-source.mp4';
    if (!is_file($source)) {
        throw new LogicException('Source de test absente.');
    }
    for ($i = 1; $i <= 6; $i++) {
        $title = 'Encodage local ' . $i;
        $request = new TrainingRequestEntity($workspace, $author, $title, TrainingSoftware::INGESTED_VIDEO);
        $request->entitle($title);
        $request->initializeIngestedScenario([
            'titre' => $title, 'introduction' => '', 'etapes' => [], 'conclusion' => '',
        ], $author);
        $chapters = [['step' => 1, 'start_ms' => 0, 'end_ms' => 15000]];
        $asset = new MediaAssetEntity(null, (int) filesize($source), hash_file('sha256', $source), 15000, $chapters, $request);
        $asset->narrate(['video_vision' => [
            'recommended_audio_mode' => 'keep_original_only', 'source_duration_ms' => 15000,
            'source_captions' => [['start_ms' => 0, 'end_ms' => 8000, 'text' => 'Son et image de test.']],
        ]]);
        $app->get(MediaStore::class)->putFile($asset->sourceKey(), $source);
        $asset->uploaded();
        $em->persist($request);
        $em->persist($asset);
    }
    $em->flush();
}

$db = $em->getConnection();
$rows = $db->fetchAllAssociative(<<<'SQL'
    SELECT BIN_TO_UUID(id) AS id, status, render, attempts, duration_ms,
           TIMESTAMPDIFF(SECOND,created_at,updated_at) AS elapsed_seconds,
           JSON_LENGTH(output,'$.renditions') AS renditions
    FROM media_asset WHERE workspace_id=UUID_TO_BIN(?) ORDER BY created_at DESC, id DESC LIMIT 6
    SQL, [(string) $workspace->getId()]);

$withToken = getenv('CHARGE_MEDIA_STEP') === 'player';
echo json_encode(['jobs' => $rows] + ($withToken ? [
    'workspace' => (string) $workspace->getId(),
    'token' => (new UserJwt($author, 1800))->getJwtString(),
] : []), JSON_THROW_ON_ERROR);
