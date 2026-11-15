<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use DateTimeImmutable;
use Learning\Application\Reminders;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;

/**
 * The reminders (lot 6, palier 4, PR 4): the company sets the days and the two e-mails; the cron sends
 * each one due once, for the mandatory assignments not finished, with the bell, and writes the history.
 */
final class RemindersTest extends AgentTestCase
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

    public function testTheDaysSetAreSentOnceWithTheBellAndTheHistory(): void
    {
        $course = $this->course('Insérer un tableau');
        $tomorrow = date('Y-m-d', strtotime('+1 day'));
        $made = $this->json($this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $course, 'target' => 'team', 'team' => (string) $this->c->team->getId(), 'mandatory' => true, 'due_on' => $tomorrow]))['data'];
        $advised = $this->course('Mettre en forme');
        $this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $advised, 'target' => 'company', 'mandatory' => false, 'due_on' => $tomorrow]);

        $saved = $this->request('PUT', "$this->base/reminders", $this->c->admin, ['enabled' => true, 'days_before' => [1, 1], 'days_after' => [2], 'subject_before' => 'Vite : {formation} pour le {échéance}', 'body_before' => "Salut {prénom},\nil reste un jour."]);
        self::assertSame(200, $saved->getStatusCode(), (string) $saved->getBody());
        self::assertSame([[1], [2]], [$this->json($saved)['data']['rule']['days_before'], $this->json($saved)['data']['rule']['days_after']]);

        // The day before: one e-mail, to the member of the team only, the fields filled; the bell; the history.
        $sent = count($this->mails->sent);
        $this->cron();
        self::assertCount($sent + 1, $this->mails->sent, 'the advised one is not reminded');
        $mail = $this->mails->sent[$sent]->getOriginalMessage();
        self::assertSame(['Vite : Insérer un tableau pour le ' . date('d/m/Y', strtotime($tomorrow)), (string) $this->c->learner->getEmail()?->value], [$mail->getSubject(), $mail->getTo()[0]->getAddress()]);
        self::assertStringContainsString('Salut ' . $this->c->learner->getFirstName()->value . ',<br />', (string) $mail->getHtmlBody());
        $bell = $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'][0];
        self::assertSame(['due_soon', 'Insérer un tableau', "/app/learn/$course", $tomorrow], [$bell['kind'], $bell['title'], $bell['href'], $bell['body']]);
        $history = $this->json($this->request('GET', "$this->base/reminders", $this->c->admin))['data']['history'];
        self::assertSame([['Insérer un tableau', 'before', 1, false]], array_map(static fn(array $h): array => [$h['title'], $h['moment'], $h['days'], $h['failed']], $history));

        // Once: the cron again, then the rule saved again (looked at again today): nothing more.
        $this->cron();
        $this->request('PUT', "$this->base/reminders", $this->c->admin, ['days_before' => [1], 'days_after' => [2]]);
        $this->cron();
        self::assertCount($sent + 1, $this->mails->sent);

        // Two days late, the e-mail does not leave: the text of the company by default, the failure in the history.
        $this->connection()->executeStatement('UPDATE assignment SET due_on = ? WHERE id = ?', [date('Y-m-d', strtotime('-2 days')), (new Id($made['id']))->getValue()->getBytes()]);
        $this->request('PUT', "$this->base/reminders", $this->c->admin, ['days_before' => [1], 'days_after' => [2]]);
        $this->mails->failing = true;
        $this->cron();
        $history = $this->json($this->request('GET', "$this->base/reminders", $this->c->admin))['data']['history'];
        self::assertSame(['after', 2, true], [$history[0]['moment'], $history[0]['days'], $history[0]['failed']]);
        self::assertSame('overdue', $this->json($this->request('GET', "$this->base/notifications", $this->c->learner))['data'][0]['kind']);

        // Turned off: nothing.
        $this->mails->failing = false;
        $this->connection()->executeStatement('UPDATE assignment SET due_on = ? WHERE id = ?', [$tomorrow, (new Id($made['id']))->getValue()->getBytes()]);
        $this->connection()->executeStatement('DELETE FROM reminder_log');
        $this->request('PUT', "$this->base/reminders", $this->c->admin, ['enabled' => false, 'days_before' => [1], 'days_after' => [2]]);
        $sent = count($this->mails->sent);
        $this->cron();
        self::assertCount($sent, $this->mails->sent);
    }

    public function testWhoSetsThemWhatIsRefusedAndTheOtherCompany(): void
    {
        foreach (['creator' => $this->c->creator, 'learner' => $this->c->learner] as $who => $user) {
            self::assertSame(403, $this->request('GET', "$this->base/reminders", $user)->getStatusCode(), $who);
            self::assertSame(403, $this->request('PUT', "$this->base/reminders", $user, ['enabled' => false])->getStatusCode(), $who);
        }
        $refusals = [
            'a day too far' => ['days_before' => [61]],
            'six days' => ['days_after' => [1, 2, 3, 4, 5, 6]],
            'the due day is not late' => ['days_after' => [0]],
            'a day as text' => ['days_before' => ['3']],
            'no subject' => ['subject_after' => ' '],
            'on as text' => ['enabled' => 'oui'],
        ];
        foreach ($refusals as $case => $body) {
            $answer = $this->request('PUT', "$this->base/reminders", $this->c->admin, $body);
            self::assertSame([422, 'invalid_reminders'], [$answer->getStatusCode(), $this->json($answer)['code'] ?? null], $case);
        }
        self::assertSame(Reminders::defaults(), $this->json($this->request('GET', "$this->base/reminders", $this->c->owner))['data']['rule'], 'nothing saved');

        // What one company sets and sends, the other does not see.
        $course = $this->course('Insérer un tableau');
        $this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $course, 'target' => 'company', 'mandatory' => true, 'due_on' => date('Y-m-d', strtotime('+3 days'))]);
        $this->request('PUT', "$this->base/reminders", $this->c->admin, ['subject_before' => 'Le nôtre']);
        $this->cron();
        self::assertNotSame([], $this->json($this->request('GET', "$this->base/reminders", $this->c->admin))['data']['history']);
        $other = $this->company('autre');
        $theirs = $this->json($this->request('GET', "/api/workspaces/{$other->id()}/reminders", $other->admin))['data'];
        self::assertSame([Reminders::defaults(), []], [$theirs['rule'], $theirs['history']]);
        self::assertSame(404, $this->request('GET', "$this->base/reminders", $other->admin)->getStatusCode());
    }

    /** One run of the cron, as cron.php runs it: outside any company. */
    private function cron(): void
    {
        $this->em()->clear();
        $this->service(WorkspaceScope::class)->disable();
        $this->service(Reminders::class)->send(new DateTimeImmutable());
        $this->service(WorkspaceScope::class)->reset();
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
}
