<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Shared\Infrastructure\Email\EmailService;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Tests\Support\RecordingTransport;

/** An invitation whose link was not sent does not exist. */
final class InvitationEmailTest extends HttpTestCase
{
    private RecordingTransport $transport;
    private Company $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport = $this->service(TransportInterface::class);
        $this->transport->failing = false;
        $this->c = $this->company('mail');
    }

    protected function tearDown(): void
    {
        $this->transport->failing = false;
        parent::tearDown();
    }

    public function testTheLinkLeavesWithTheInvitation(): void
    {
        $sent = count($this->transport->sent);

        self::assertSame(200, $this->invite()->getStatusCode());

        self::assertCount($sent + 1, $this->transport->sent);
        self::assertStringContainsString(
            '/app/workspace/invitations/',
            $this->transport->sent[$sent]->getOriginalMessage()->getHtmlBody(),
        );
    }

    public function testAnE_mailThatDoesNotLeaveFailsVisiblyAndLeavesNothing(): void
    {
        $this->transport->failing = true;

        $response = $this->invite();

        self::assertSame(502, $response->getStatusCode());
        self::assertSame('invitation_email_failed', $this->json($response)['code'] ?? null, (string) $response->getBody());
        self::assertSame(0, (int) $this->connection()->fetchOne(
            "SELECT COUNT(*) FROM workspace_invitation WHERE email = 'nouvelle@mail.test'",
        ));
    }

    public function testNoMailConfiguredIsAFailureNotASuccess(): void
    {
        $service = new EmailService(
            new NullTransport(),
            $this->service(\Twig\Loader\FilesystemLoader::class),
            $this->service(\Twig\Environment::class),
            $this->service(\Option\Infrastructure\OptionResolver::class),
            $this->service('config.dirs.root'),
            fromAddress: 'noreply@agent-formation.test',
        );

        $this->expectException(\Shared\Infrastructure\Email\EmailDeliveryException::class);

        $service->sendTemplateOrFail('someone@mail.test', '@emails/subscription-expiring.twig', [
            'workspace_name' => 'Societe',
            'paid_until' => '01/12/2026',
            'renew_url' => 'https://agent-formation.test/app/billing/plans',
        ]);
    }

    public function testAFreshStackSendsTheVerificationAnInvitedPersonNeeds(): void
    {
        $person = new \User\Domain\Entities\UserEntity(
            new \User\Domain\ValueObjects\Email('nouvelle@mail.test'),
            new \User\Domain\ValueObjects\FirstName('Awa'),
            new \User\Domain\ValueObjects\LastName('Kone'),
        );
        $sent = count($this->transport->sent);

        $this->service(\User\Infrastructure\Services\VerificationEmailService::class)->send($person);

        self::assertCount($sent + 1, $this->transport->sent);
        self::assertStringContainsString('/verification/email/', $this->transport->sent[$sent]->getOriginalMessage()->getHtmlBody());
    }

    private function invite():\Psr\Http\Message\ResponseInterface
    {
        return $this->request(
            'POST',
            "/api/workspaces/{$this->c->id()}/invitations",
            $this->c->owner,
            ['email' => 'nouvelle@mail.test'],
        );
    }
}
