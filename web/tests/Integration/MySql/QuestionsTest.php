<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Conversation\Application\ConversationToolbox;
use Conversation\Domain\Entities\ConversationEntity;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;
use User\Domain\Entities\UserEntity;

/**
 * The questions of a course (lot 6, palier 5, PR 3): asked by whoever is enrolled, on a lesson and at its second;
 * who builds the courses is told and finds them to answer; anyone enrolled answers; the answer kept by the author
 * or the training team, told by the bell and by e-mail; searched; the other company sees and reaches none;
 * from the thread, read only.
 */
final class QuestionsTest extends AgentTestCase
{
    private string $base;
    private RecordingTransport $mails;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $this->mails = $this->service(TransportInterface::class);
        $this->mails->failing = false;
    }

    public function testAskedAnsweredKeptAndTold(): void
    {
        [$course, $lesson] = $this->course('Insérer un tableau');
        $questions = "$this->base/catalogue/$course/questions";

        // Not enrolled: read, but neither ask nor answer.
        self::assertSame(200, $this->request('GET', $questions, $this->c->learner)->getStatusCode());
        $refused = $this->request('POST', $questions, $this->c->learner, ['title' => 'Avant de commencer ?']);
        self::assertSame([403, 'question_not_allowed'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);

        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        foreach (['no title' => ['body' => 'x'], 'a title too long' => ['title' => str_repeat('a', 201)], 'another lesson' => ['title' => 'Ici ?', 'lesson' => $this->c->id()]] as $case => $body) {
            $answer = $this->request('POST', $questions, $this->c->learner, $body);
            self::assertSame([422, 'invalid_question'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $asked = $this->request('POST', $questions, $this->c->learner, ['title' => '  Où est   le bouton ? ', 'body' => 'Je ne le vois pas.', 'lesson' => $lesson, 'at_ms' => 65000]);
        self::assertSame(201, $asked->getStatusCode(), (string) $asked->getBody());
        $question = $this->json($asked)['data'];
        self::assertSame(['Où est le bouton ?', $lesson, 65000, true, [], true], [$question['title'], $question['lesson']['id'], $question['at_ms'], $question['mine'], $question['answers'], $question['can_accept']]);

        // Who built the course and the admins are told; it is in the questions to answer.
        foreach ([$this->c->creator, $this->c->admin, $this->c->owner] as $who) {
            $bell = $this->json($this->request('GET', "$this->base/notifications", $who))['data'][0];
            self::assertSame(['question', 'Où est le bouton ?', "/app/questions?course=$course&question={$question['id']}"], [$bell['kind'], $bell['title'], $bell['href']]);
        }
        self::assertSame([], $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'], 'not its author');
        self::assertSame(403, $this->request('GET', "$this->base/questions", $this->c->learner)->getStatusCode());
        self::assertSame([$question['id']], array_column($this->json($this->request('GET', "$this->base/questions", $this->c->creator))['data'], 'id'));

        // The admin answers, not enrolled: its author is told, by the bell alone.
        $sent = count($this->mails->sent);
        $thread = $this->json($this->request('POST', "$questions/{$question['id']}/answers", $this->c->admin, ['body' => 'En haut à droite.']))['data'];
        self::assertSame([['En haut à droite.', true, false]], array_map(static fn(array $a): array => [$a['body'], $a['staff'], $a['accepted']], $thread['answers']));
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'][0];
        self::assertSame(['question_answer', "/app/learn/$course?lesson=$lesson&at=65000&question={$question['id']}"], [$bell['kind'], $bell['href']]);
        self::assertCount($sent, $this->mails->sent, 'an answer sends no e-mail');

        // The creator keeps it: the author is told by the bell and by e-mail, the answer's author by the bell.
        $answer = $thread['answers'][0]['id'];
        $kept = $this->json($this->request('PUT', "$questions/{$question['id']}/accepted", $this->c->creator, ['answer' => $answer]))['data'];
        self::assertTrue($kept['solved']);
        self::assertTrue($kept['answers'][0]['accepted']);
        self::assertSame('question_solved', $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'][0]['kind']);
        self::assertSame('answer_accepted', $this->json($this->request('GET', "$this->base/notifications", $this->c->admin))['data'][0]['kind']);
        self::assertCount($sent + 1, $this->mails->sent);
        $mail = $this->mails->sent[$sent]->getOriginalMessage();
        self::assertSame(['Réponse à votre question : Où est le bouton ?', (string) $this->c->learner->getEmail()?->value], [$mail->getSubject(), $mail->getTo()[0]->getAddress()]);
        self::assertSame([], $this->json($this->request('GET', "$this->base/questions", $this->c->creator))['data'], 'answered: no longer to answer');
        $this->request('PUT', "$questions/{$question['id']}/accepted", $this->c->creator, ['answer' => $answer]);
        self::assertCount($sent + 1, $this->mails->sent, 'kept again: told once');

        // Searched, by lesson and by words, in the answers too.
        self::assertSame([$question['id']], array_column($this->json($this->request('GET', "$questions?lesson=$lesson&q=droite", $this->c->learner))['data'], 'id'));
        self::assertSame([], $this->json($this->request('GET', "$questions?q=introuvable", $this->c->learner))['data']);
        self::assertSame([], $this->json($this->request('GET', "$questions?q=%25", $this->c->learner))['data'], 'a % is a character, not a joker');
    }

    public function testWhoKeepsAnAnswer(): void
    {
        [$course, $lesson] = $this->course('Insérer un tableau');
        $questions = "$this->base/catalogue/$course/questions";
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $question = $this->json($this->request('POST', $questions, $this->c->admin, ['title' => 'Et les styles ?', 'lesson' => $lesson]))['data'];

        // Anyone enrolled answers; only the author or the training team keeps it.
        $thread = $this->json($this->request('POST', "$questions/{$question['id']}/answers", $this->c->learner, ['body' => 'Dans l’onglet Accueil.']))['data'];
        self::assertSame([false, false], [$thread['can_accept'], $thread['answers'][0]['staff']]);
        $refused = $this->request('PUT', "$questions/{$question['id']}/accepted", $this->c->learner, ['answer' => $thread['answers'][0]['id']]);
        self::assertSame([403, 'question_not_allowed'], [$refused->getStatusCode(), $this->json($refused)['code'] ?? null]);
        self::assertSame(422, $this->request('POST', "$questions/{$question['id']}/answers", $this->c->learner, ['body' => '  '])->getStatusCode(), 'an empty answer');
        $kept = $this->json($this->request('PUT', "$questions/{$question['id']}/accepted", $this->c->admin, ['answer' => $thread['answers'][0]['id']]))['data'];
        self::assertTrue($kept['solved']);
        $none = $this->json($this->request('PUT', "$questions/{$question['id']}/accepted", $this->c->admin, ['answer' => null]))['data'];
        self::assertFalse($none['solved'], 'no longer kept');
    }

    public function testTheOtherCompanyAndADraft(): void
    {
        [$course, $lesson] = $this->course('Insérer un tableau');
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $question = $this->json($this->request('POST', "$this->base/catalogue/$course/questions", $this->c->learner, ['title' => 'La nôtre', 'lesson' => $lesson]))['data'];

        $draft = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Brouillon']))['data']['id'];
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/$draft/questions", $this->c->learner)->getStatusCode(), 'a draft is not read');

        $other = $this->company('autre');
        $theirs = "/api/workspaces/{$other->id()}";
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/$course/questions", $other->learner)->getStatusCode());
        foreach ([$other->learner, $other->creator] as $who) {
            self::assertSame(404, $this->request('GET', "$theirs/catalogue/$course/questions/{$question['id']}", $who)->getStatusCode());
            self::assertSame(404, $this->request('POST', "$theirs/catalogue/$course/questions/{$question['id']}/answers", $who, ['body' => 'Intrus'])->getStatusCode());
            self::assertSame(404, $this->request('PUT', "$theirs/catalogue/$course/questions/{$question['id']}/accepted", $who, ['answer' => null])->getStatusCode());
        }
        self::assertSame([], $this->json($this->request('GET', "$theirs/questions", $other->creator))['data']);
        self::assertSame([], $this->json($this->request('GET', "$this->base/catalogue/$course/questions/{$question['id']}", $this->c->learner))['data']['answers']);
    }

    public function testFromTheThreadReadOnly(): void
    {
        [$course, $lesson] = $this->course('Insérer un tableau');
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $this->request('POST', "$this->base/catalogue/$course/questions", $this->c->learner, ['title' => 'Où est le bouton ?', 'lesson' => $lesson]);
        $thread = $this->json($this->request('POST', "$this->base/conversations", $this->c->creator, []))['id'];
        self::assertFalse($this->service(ConversationToolbox::class)->needsConfirmation('open_questions', $this->conversation($thread), []), 'read only: no click');

        [$done, $failed] = $this->call($thread, 'open_questions', []);
        self::assertFalse($failed, json_encode($done) ?: '');
        self::assertSame([1, 'Où est le bouton ?', 'Insérer un tableau', 'Lire'], [$done['count'], $done['questions'][0]['title'], $done['questions'][0]['course'], $done['questions'][0]['lesson']]);
        [, $failed] = $this->call($thread, 'open_questions', [], $this->c->learner);
        self::assertTrue($failed, 'only the creator of the thread');
    }

    /** @return array{0: string, 1: string} a published course of one text lesson, and that lesson */
    private function course(string $title): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $made = $this->json($this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']))['data'];
        $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return [$course['id'], $made['sections'][0]['lessons'][0]['id']];
    }

    private function conversation(string $thread): ConversationEntity
    {
        $conversation = $this->em()->find(ConversationEntity::class, new Id($thread));
        self::assertNotNull($conversation);

        return $conversation;
    }

    /**
     * @param array<string,mixed> $input
     * @return array{0: array<string,mixed>, 1: bool}
     */
    private function call(string $thread, string $tool, array $input, ?UserEntity $as = null): array
    {
        $this->em()->clear();
        $conversation = $this->conversation($thread);
        $user = $this->em()->find(UserEntity::class, ($as ?? $this->c->creator)->getId());
        self::assertNotNull($user);
        $this->scope()->reset();
        $this->scope()->enter($conversation->getWorkspace(), $user);
        $answer = $this->service(ConversationToolbox::class)->call($tool, $conversation, $user, $input);
        $this->em()->flush();

        return $answer;
    }
}
