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
 * The announcements of a course (lot 6, palier 5, PR 1): who builds the courses writes them; everyone enrolled is
 * told by the bell and by e-mail, once; whoever may read the course reads them; a learner writes none; the other
 * company sees and reaches none; from the thread, only on a click.
 */
final class AnnouncementsTest extends AgentTestCase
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

    public function testAnAnnouncementIsToldToEveryoneEnrolledAndReadInTheCatalogue(): void
    {
        $course = $this->course('Insérer un tableau');
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $path = "$this->base/courses/$course/announcements";

        $sent = count($this->mails->sent);
        $posted = $this->request('POST', $path, $this->c->creator, ['title' => '  Nouvelle   leçon ', 'body' => "Une leçon **ajoutée** sur les styles."]);
        self::assertSame(201, $posted->getStatusCode(), (string) $posted->getBody());
        $made = $this->json($posted)['data'];
        self::assertSame(['Nouvelle leçon', 1], [$made['title'], $made['told']], 'told to the one enrolled, not to its author');

        // The bell and the e-mail of the learner.
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'][0];
        self::assertSame(['announcement', 'Nouvelle leçon', "/app/learn/$course", 'Insérer un tableau'], [$bell['kind'], $bell['title'], $bell['href'], $bell['body']]);
        self::assertCount($sent + 1, $this->mails->sent);
        $mail = $this->mails->sent[$sent]->getOriginalMessage();
        self::assertSame(['Annonce : Nouvelle leçon', (string) $this->c->learner->getEmail()?->value], [$mail->getSubject(), $mail->getTo()[0]->getAddress()]);

        // Read in the catalogue by the learner; an edit tells no one again; removed, gone.
        $read = $this->json($this->request('GET', "$this->base/catalogue/$course/announcements", $this->c->learner))['data'];
        self::assertSame([['Nouvelle leçon', 'Une leçon **ajoutée** sur les styles.']], array_map(static fn(array $a): array => [$a['title'], $a['body']], $read));
        $edited = $this->request('PATCH', "$path/{$made['id']}", $this->c->admin, ['body' => 'Corrigé.']);
        self::assertSame(['Nouvelle leçon', 'Corrigé.'], [$this->json($edited)['data']['title'], $this->json($edited)['data']['body']]);
        self::assertCount($sent + 1, $this->mails->sent, 'an edit sends nothing');
        self::assertSame(204, $this->request('DELETE', "$path/{$made['id']}", $this->c->creator)->getStatusCode());
        self::assertSame([], $this->json($this->request('GET', "$this->base/catalogue/$course/announcements", $this->c->learner))['data']);
    }

    public function testWhoWritesWhatIsRefusedAndTheOtherCompany(): void
    {
        $course = $this->course('Insérer un tableau');
        $path = "$this->base/courses/$course/announcements";
        self::assertSame(403, $this->request('POST', $path, $this->c->learner, ['title' => 'Moi', 'body' => 'Non.'])->getStatusCode(), 'a learner writes none');
        foreach (['no title' => ['body' => 'Texte.'], 'no text' => ['title' => 'Titre'], 'a title too long' => ['title' => str_repeat('a', 201), 'body' => 'x']] as $case => $body) {
            $answer = $this->request('POST', $path, $this->c->creator, $body);
            self::assertSame([422, 'invalid_announcement'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        $made = $this->json($this->request('POST', $path, $this->c->creator, ['title' => 'La nôtre', 'body' => 'Texte.']))['data'];

        // A draft is not in the catalogue: its announcements neither.
        $draft = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Brouillon']))['data']['id'];
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/$draft/announcements", $this->c->learner)->getStatusCode());

        $other = $this->company('autre');
        $theirs = "/api/workspaces/{$other->id()}";
        self::assertSame(404, $this->request('GET', "$this->base/catalogue/$course/announcements", $other->learner)->getStatusCode());
        self::assertSame(404, $this->request('GET', "$theirs/catalogue/$course/announcements", $other->learner)->getStatusCode());
        self::assertSame(404, $this->request('POST', "$theirs/courses/$course/announcements", $other->creator, ['title' => 'Intrus', 'body' => 'x'])->getStatusCode());
        self::assertSame(404, $this->request('PATCH', "$theirs/courses/$course/announcements/{$made['id']}", $other->admin, ['title' => 'Intrus'])->getStatusCode());
        self::assertSame(['La nôtre'], array_column($this->json($this->request('GET', $path, $this->c->creator))['data'], 'title'));
    }

    public function testFromTheThreadOnlyOnAClick(): void
    {
        $course = $this->course('Insérer un tableau');
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $thread = $this->json($this->request('POST', "$this->base/conversations", $this->c->creator, []))['id'];
        $toolbox = $this->service(ConversationToolbox::class);
        self::assertTrue($toolbox->needsConfirmation('post_announcement', $this->conversation($thread), []), 'always a click');

        [$done, $failed] = $this->call($thread, 'post_announcement', ['course' => $course, 'title' => 'Depuis le fil', 'body' => 'Bonjour à tous.']);
        self::assertFalse($failed, json_encode($done) ?: '');
        self::assertSame(1, $done['announcement']['told']);
        [, $failed] = $this->call($thread, 'post_announcement', ['course' => $course, 'title' => 'Moi', 'body' => 'x'], $this->c->learner);
        self::assertTrue($failed, 'only the creator of the thread');
        $other = $this->company('autre');
        $foreign = $this->json($this->request('POST', "/api/workspaces/{$other->id()}/courses", $other->creator, ['title' => 'La leur']))['data']['id'];
        [, $failed] = $this->call($thread, 'post_announcement', ['course' => $foreign, 'title' => 'Ailleurs', 'body' => 'x']);
        self::assertTrue($failed, 'a course of another company');
        self::assertSame(['Depuis le fil'], array_column($this->json($this->request('GET', "$this->base/catalogue/$course/announcements", $this->c->learner))['data'], 'title'));
    }

    /** A published course of one text lesson. */
    private function course(string $title): string
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']);
        $done = $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return $course['id'];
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
