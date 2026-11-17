<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use DateTimeImmutable;
use Learning\Application\Certificates;
use Learning\Application\Reminders;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;
use User\Domain\ValueObjects\Role;

/**
 * The default templates (lot 6, palier 7, PR 3): the super-admin alone writes the certificate and the two e-mails
 * of the reminders of the platform, checked as a company's own; a company follows each text it has not changed,
 * at once, the certificate it delivers and the reminders it sends included; a text it changed stays its own; the
 * cron of the reminders never turns a text followed into a text of the company.
 */
final class DefaultTemplatesTest extends AgentTestCase
{
    private const CERTIFICATE = ['title' => 'Certificat de la plateforme', 'sentence' => 'a terminé', 'signer_name' => 'Awa Diallo', 'signer_role' => 'Responsable'];
    private const REMINDERS = ['subject_before' => 'Bientôt : {formation}', 'body_before' => 'Bonjour {prénom}, bientôt.', 'subject_after' => 'Retard : {formation}', 'body_after' => 'Bonjour {prénom}, en retard.'];

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
    }

    public function testTheSuperAdminAloneWritesThemChecked(): void
    {
        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();

        self::assertSame(401, $this->request('POST', '/admin/api/options', $this->c->owner, ['certificate' => self::CERTIFICATE])->getStatusCode());
        foreach (['no title' => ['certificate' => ['title' => ' '] + self::CERTIFICATE], 'no text after' => ['reminders' => ['body_after' => ''] + self::REMINDERS]] as $case => $body) {
            self::assertSame(422, $this->request('POST', '/admin/api/options', $root, $body)->getStatusCode(), $case);
        }
        $saved = $this->request('POST', '/admin/api/options', $root, ['certificate' => ['title' => '  Certificat   de la plateforme '] + self::CERTIFICATE, 'reminders' => self::REMINDERS]);
        self::assertSame(204, $saved->getStatusCode(), (string) $saved->getBody());

        $stored = fn(string $key): array => json_decode((string) $this->connection()->fetchOne('SELECT `value` FROM `option` WHERE `key` = ?', [$key]), true);
        self::assertSame([self::CERTIFICATE, self::REMINDERS], [$stored('certificate'), $stored('reminders')], 'checked, the spaces tidied');
        self::assertSame(Certificates::PROVIDED, $this->json($this->request('GET', '/admin/api/settings', $root))['templates']['certificate'], 'the texts provided, to fill the form');
    }

    public function testACompanyFollowsEachTextItHasNotChanged(): void
    {
        $this->platform();
        $db = $this->connection();

        // Nothing changed: the platform's, in what the company reads and in what it may go back to.
        $read = $this->json($this->request('GET', "$this->base/certificates", $this->c->admin))['data'];
        self::assertSame([self::CERTIFICATE, self::CERTIFICATE], [$read['template'], $read['defaults']]);

        // Only the signer changed: the other texts keep following the platform.
        $this->request('PUT', "$this->base/certificates/template", $this->c->admin, ['signer_name' => 'Yves Sieni'] + self::CERTIFICATE);
        self::assertSame([null, 'Yves Sieni'], array_values($db->fetchAssociative('SELECT title, signer_name FROM certificate_template')));
        [$course, $lesson] = $this->course('Insérer un tableau');
        $this->request('POST', "$this->base/catalogue/$course/enrollment", $this->c->learner);
        $this->request('PUT', "$this->base/catalogue/$course/lessons/$lesson/progress", $this->c->learner, ['completed' => true]);
        $this->service(Certificates::class)->deliver();
        $printed = json_decode((string) $db->fetchOne('SELECT template FROM certificate'), true);
        self::assertSame(['Certificat de la plateforme', 'Yves Sieni'], [$printed['title'], $printed['signer_name']]);

        // The reminders: only the days changed, the e-mails stay the platform's; the cron writes only its day.
        $this->request('PUT', "$this->base/reminders", $this->c->admin, ['days_before' => [1]] + self::REMINDERS);
        self::assertSame([null, null], array_values($db->fetchAssociative('SELECT subject_before, body_after FROM reminder_rule')));
        [$other] = $this->course('Mettre en forme');
        $this->request('POST', "$this->base/assignments", $this->c->creator, ['course' => $other, 'target' => 'team', 'team' => (string) $this->c->team->getId(), 'mandatory' => true, 'due_on' => date('Y-m-d', strtotime('+1 day'))]);
        $mails = $this->service(TransportInterface::class);
        self::assertInstanceOf(RecordingTransport::class, $mails);
        $mails->failing = false;
        $sent = count($mails->sent);
        $this->em()->clear();
        $this->service(WorkspaceScope::class)->disable();
        $this->service(Reminders::class)->send(new DateTimeImmutable());
        $this->service(WorkspaceScope::class)->reset();
        self::assertSame('Bientôt : Mettre en forme', $mails->sent[$sent]->getOriginalMessage()->getSubject());
        self::assertSame([null, date('Y-m-d')], array_values($db->fetchAssociative('SELECT subject_before, last_run_on FROM reminder_rule')));

        // A text the company writes stays its own.
        $rule = $this->json($this->request('PUT', "$this->base/reminders", $this->c->admin, ['subject_before' => 'À nous : {formation}']))['data']['rule'];
        self::assertSame(['À nous : {formation}', self::REMINDERS['subject_after']], [$rule['subject_before'], $rule['subject_after']]);
        self::assertSame(['À nous : {formation}', null], array_values($db->fetchAssociative('SELECT subject_before, subject_after FROM reminder_rule')));
    }

    /** The templates of the platform, saved by the super-admin. */
    private function platform(): void
    {
        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();
        $saved = $this->request('POST', '/admin/api/options', $root, ['certificate' => self::CERTIFICATE, 'reminders' => self::REMINDERS]);
        self::assertSame(204, $saved->getStatusCode(), (string) $saved->getBody());
    }

    /** @return array{0: string, 1: string} a published course of one text lesson, and that lesson */
    private function course(string $title): array
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => $title]))['data'];
        $made = $this->json($this->request('POST', "$this->base/courses/{$course['id']}/sections/{$course['sections'][0]['id']}/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => 'Le texte.']))['data'];
        $this->request('PATCH', "$this->base/courses/{$course['id']}", $this->c->creator, ['status' => 'published']);

        return [$course['id'], $made['sections'][0]['lessons'][0]['id']];
    }
}
