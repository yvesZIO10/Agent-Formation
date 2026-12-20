<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\MediaPlayback;
use Agent\Application\Narrations;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Application\SourceCaptions;
use Learning\Domain\Entities\TutorialEntity;

final class SourceCaptionsTest extends AgentTestCase
{
    private const CUES = [[730, 3000, 'Si le billet indique balcon,'], [3060, 6250, 'prenez la porte trois.'], [6330, 9900, 'La cinq dessert le parterre.']];

    private function film(): MediaAssetEntity
    {
        $request = new TrainingRequestEntity($this->c->workspace, $this->c->owner, 'Accueil du théâtre');
        $film = new MediaAssetEntity(null, 350, hash('sha256', 'théâtre'), 11000, [], $request);
        $film->narrate(['film' => ['cues' => self::CUES]]);
        $film->ready([], '', 11000);
        $this->em()->persist($request);
        $this->em()->persist($film);
        $this->em()->flush();

        return $film;
    }

    private function recover(int $durationMs = 11000, int $size = 350, string $content = 'théâtre'): ?array
    {
        return SourceCaptions::fromStudio(
            $this->em()->getConnection(), $this->c->workspace, $this->c->owner, hash('sha256', $content), $size, $durationMs,
        );
    }

    public function testOriginalSoundRecoversTheCompleteFilmWebVttAndNeverFollowsACut(): void
    {
        $film = $this->film();
        $cues = $this->recover();
        self::assertSame(['start_ms' => 6330, 'end_ms' => 9900, 'text' => 'La cinq dessert le parterre.'], $cues[2]);
        $request = new TrainingRequestEntity($this->c->workspace, $this->c->owner, 'Cours', TrainingSoftware::INGESTED_VIDEO);
        $import = new MediaAssetEntity(null, 350, $film->getSha256(), 11000, [], $request);
        $vision = ['source_duration_ms' => 11000, 'source_captions' => $cues, 'recommended_audio_mode' => Narrations::AUDIO_KEEP_ORIGINAL];
        $import->narrate(['video_vision' => $vision]);
        $import->ready([], '', 11000);
        $player = $this->service(MediaPlayback::class);
        self::assertSame($player->subtitles($film), $player->subtitles($import));
        $import->ready([], '', 6800);
        self::assertSame("WEBVTT\n", $player->subtitles($import));
        $import->ready([], '', 11000);
        $import->narrate(['video_vision' => $vision, 'edits' => ['audio_mode' => Narrations::AUDIO_REPLACE]]);
        self::assertStringNotContainsString('parterre', $player->subtitles($import));
    }

    public function testWorkspaceAuthorDigestSizeAndDurationAreRequired(): void
    {
        $film = $this->film();
        $db = $this->em()->getConnection();
        $other = $this->company('autre');
        self::assertNull(SourceCaptions::fromStudio($db, $other->workspace, $this->c->owner, $film->getSha256(), 350, 11000));
        self::assertNull(SourceCaptions::fromStudio($db, $this->c->workspace, $this->c->creator, $film->getSha256(), 350, 11000));
        self::assertNull($this->recover(content: 'théâtre 2'));
        self::assertNull($this->recover(size: 349));
        self::assertNull($this->recover(11101));
        self::assertNull($this->recover(10899));
        self::assertCount(3, $this->recover(11029));
    }

    public function testUnpublishedRevisionAndArchivedTutorialNeverSupplyCaptions(): void
    {
        $film = $this->film();
        $film->markPendingValidation();
        $this->em()->flush();
        self::assertNull($this->recover());
        $film->archiveVersion();
        $this->em()->flush();
        self::assertNull($this->recover());
        $film->publishCandidate();
        $tutorial = new TutorialEntity($film->getTrainingRequest(), 'Accueil', null);
        $this->em()->persist($tutorial);
        $this->em()->flush();
        self::assertCount(3, $this->recover());
        $tutorial->archive(true);
        $this->em()->flush();
        self::assertNull($this->recover());
    }

    public function testPartialInvalidOrNonFilmTracksFallBackToAnalysisAsAWhole(): void
    {
        $film = $this->film();
        foreach ([[], [[730, 3000]], [[-1, 800, 'Début']], [[0, 900, 'Début'], [850, 4000, 'Fin']],
            [[0, 500, 'Début'], [600, 610, ' ']], [[110, 110, 'Vide']], [[800, 11001, 'Trop long']], [['0', 400, 'Texte']]] as $track) {
            $film->narrate(['film' => ['cues' => $track]]);
            $this->em()->flush();
            self::assertNull($this->recover());
        }
        $film->narrate(['video_vision' => ['cues' => self::CUES]]);
        $this->em()->flush();
        self::assertNull($this->recover());
    }
}
