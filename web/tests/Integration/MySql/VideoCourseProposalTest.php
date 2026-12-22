<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Conversation\Application\VideoCourseProposal;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\VideoVisionJobEntity;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\QuizQuestionEntity;
use Shared\Domain\ValueObjects\Id;

final class VideoCourseProposalTest extends AgentTestCase
{
    private const SHEET = "# Les cartes du musée\n\n- **Garder** la carte bleue.";
    private const QUESTION = [
        'type' => 'single', 'prompt' => 'Quelle carte garder ?',
        'choices' => ['La rouge', 'La bleue', 'La jaune'], 'answers' => [1],
        'explanation' => 'Seule la carte bleue est réutilisable.',
    ];

    /** @return array{string, string, string} */
    private function imported(string $key): array
    {
        $company = $this->c->workspace;
        $author = $this->c->owner;
        $thread = new ConversationEntity($company, $author, 'Atelier ' . $key);
        $file = new FileEntity($company, new Storage('test'), new ObjectKey($key . '.mp4'), new Url(null), new Size(350));
        $attachment = new ConversationAttachmentEntity($thread, $file, $key . '.mp4', 'video/mp4', 'video', 350);
        $job = new VideoVisionJobEntity($thread, $attachment, $author, 'training', 'openai', 'test');
        $request = new TrainingRequestEntity($company, $author, 'Trier les cartes du musée', TrainingSoftware::INGESTED_VIDEO, null, 'Musée');
        $request->entitle('Trier les cartes');
        $request->initializeIngestedScenario(['titre' => 'Trier les cartes', 'etapes' => []], $author);
        $thread->attach($request);
        $asset = new MediaAssetEntity(null, 350, hash('sha256', $key), 12000, [], $request);
        $asset->narrate(['video_vision' => [
            'job_id' => (string) $job->getId(), 'vigilance_sheet_markdown' => self::SHEET, 'level' => 'beginner',
            'prerequisites' => ['Un jeu de cartes.'],
            'course_quiz' => ['pass_percent' => 80, 'questions' => [self::QUESTION]],
        ]]);
        $asset->ready([], '', 12000);
        $job->markCompleted(['summary' => ['objective' => 'Préparer le jeu.'], 'quiz' => [self::QUESTION]], 'Dossier');
        $job->linkAsset($asset->getId());
        foreach ([$thread, $file, $attachment, $job, $request, $asset] as $row) {
            $this->em()->persist($row);
        }
        $this->em()->flush();

        return ["/api/workspaces/{$this->c->id()}/conversations/{$thread->getId()}", (string) $job->getId(), (string) $asset->getId()];
    }

    private function propose(string $path, string $job): string
    {
        $post = $this->request('POST', "$path/messages", $this->c->owner, ['course_from_video' => $job]);
        self::assertSame(202, $post->getStatusCode(), (string) $post->getBody());
        $events = (string) $this->request('GET', "$path/events?wait=0", $this->c->owner)->getBody();
        preg_match_all('/^event: ([\w-]+)\ndata: (.+)$/m', $events, $frames, PREG_SET_ORDER);
        $latest = array_slice($frames, -4);
        self::assertSame(['user-message', 'message', 'confirmation', 'finish'], array_column($latest, 1));
        $message = json_decode($latest[1][2], true, flags: JSON_THROW_ON_ERROR);
        $card = json_decode($latest[2][2], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($message['message_id'], $card['message_id']);
        self::assertSame('waiting', json_decode($latest[3][2], true, flags: JSON_THROW_ON_ERROR)['status']);

        return "$path/tool-calls/{$card['tool_call_id']}";
    }

    public function testExplicitActionKeepsTheReviewedVideoSheetQuizAndAnswers(): void
    {
        [$path, $job, $asset] = $this->imported('musee');
        [, $otherJob] = $this->imported('theatre');
        $by = $this->c->owner;
        self::assertSame(400, $this->request('POST', "$path/messages", $by, ['course_from_video' => $otherJob])->getStatusCode());
        self::assertSame(400, $this->request('POST', "$path/messages", $by, ['course_from_video' => $job, 'text' => 'Autre demande'])->getStatusCode());
        $click = $this->propose($path, $job);
        self::assertSame(400, $this->request('POST', "$path/messages", $by, ['course_from_video' => $job])->getStatusCode());
        self::assertSame(0, $this->em()->getRepository(CourseEntity::class)->count([]));
        $result = $this->json($this->request('POST', $click, $by, ['decision' => 'confirm']));
        self::assertSame('done', $result['status'], json_encode($result, JSON_UNESCAPED_UNICODE));
        self::assertFalse($result['answering']);
        self::assertSame('draft', $result['tool_call']['result']['course']['status']);
        self::assertSame(409, $this->request('POST', $click, $by, ['decision' => 'confirm'])->getStatusCode());
        self::assertSame(1, $this->em()->getRepository(CourseEntity::class)->count([]));
        $lessons = $this->em()->getRepository(LessonEntity::class)->findBy([], ['position' => 'ASC']);
        self::assertCount(3, $lessons);
        self::assertSame($asset, (string) $lessons[0]->getVideo()->getId());
        self::assertSame(self::SHEET, $lessons[1]->getBody());
        $question = $this->em()->getRepository(QuizQuestionEntity::class)->findOneBy([]);
        self::assertSame(self::QUESTION['prompt'], $question->getPrompt());
        self::assertSame(self::QUESTION['choices'], $question->getChoices());
        self::assertSame(self::QUESTION['answers'], $question->getAnswers());
        self::assertSame(self::QUESTION['explanation'], $question->getExplanation());
    }

    public function testRefusedOrSupersededCardNeverCreatesADraft(): void
    {
        [$path, $job, $assetId] = $this->imported('pellicule');
        $click = $this->propose($path, $job);
        $cancel = $this->json($this->request('POST', $click, $this->c->owner, ['decision' => 'cancel']));
        self::assertSame('cancelled', $cancel['status']);
        self::assertFalse($cancel['answering']);
        $next = $this->propose($path, $job);
        $asset = $this->em()->find(MediaAssetEntity::class, new Id($assetId));
        $asset->archiveVersion();
        $this->em()->flush();
        $stale = $this->json($this->request('POST', $next, $this->c->owner, ['decision' => 'confirm']));
        self::assertSame('failed', $stale['status']);
        self::assertSame(0, $this->em()->getRepository(CourseEntity::class)->count([]));
        self::assertSame(400, $this->request('POST', "$path/messages", $this->c->owner, ['course_from_video' => $job])->getStatusCode());
    }

    public function testNoSheetOrInvalidQuizNeverCreatesEmptyLessons(): void
    {
        $input = VideoCourseProposal::programme('tuto', 'Test', [
            'job_id' => 'job', 'course_quiz' => ['questions' => [['answers' => [8]] + self::QUESTION]],
        ], '');
        self::assertSame(['tutorial'], array_column($input['sections'][0]['lessons'], 'type'));
        $valid = VideoCourseProposal::programme('tuto', 'Formation', [
            'job_id' => 'job', 'course_quiz' => ['questions' => [
                ['type' => 'true_false', 'prompt' => 'Est-ce bleu ?', 'answers' => [false], 'explanation' => 'C’est rouge.'],
            ]],
        ], 'Trier par couleur.');
        self::assertSame([false], $valid['sections'][0]['lessons'][1]['quiz']['questions'][0]['answers']);
    }
}
