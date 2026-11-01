<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ArrayIterator;
use ClientPresentation\Application\Services\ClientPresentationPublicAccess;
use ClientPresentation\Application\Services\ClientPresentationReviewAudit;
use ClientPresentation\Domain\Entities\ClientPresentationCommentEntity;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Entities\ClientPresentationRecipientEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationCommentNotFoundException;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Exceptions\ClientPresentationRecipientNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use DateTimeImmutable;
use Easy\Http\Message\StatusCode;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\ClientPresentations\RequestClientPresentationReviewRequestHandler;
use Presentation\RequestHandlers\Api\PublicClientPresentationEventRequestHandler;
use Presentation\RequestHandlers\Api\PublicClientPresentationReviewRequestHandler;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Shared\Infrastructure\Email\EmailService;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ClientPresentationReviewWorkflowTest extends TestCase
{
    public function testReviewRequestRejectsPresentationWithoutSentRecipients(): void
    {
        [$presentation, $user, $workspace, $presentations, $recipients, $comments] = $this->fixture();
        $email = new ReviewWorkflowEmailService();

        $response = (new RequestClientPresentationReviewRequestHandler(
            $presentations,
            $comments,
            $recipients,
            new ClientPresentationReviewAudit(),
            $email
        ))->handle($this->appRequest($presentation, $user, $workspace));

        self::assertSame(StatusCode::UNPROCESSABLE_ENTITY->value, $response->getStatusCode());
        self::assertSame([], $email->messages);
    }

    public function testReviewRequestDeduplicatesRecipientsAndWritesAudit(): void
    {
        [$presentation, $user, $workspace, $presentations, $recipients, $comments] = $this->fixture();
        $recipients->add($this->recipient($presentation, 'Client A', 'client@example.test')->markSent());
        $recipients->add($this->recipient($presentation, 'Client A duplicate', 'CLIENT@example.test')->markSent());
        $recipients->add($this->recipient($presentation, 'Client B', 'client-b@example.test')->markSent());
        $email = new ReviewWorkflowEmailService();

        $response = (new RequestClientPresentationReviewRequestHandler(
            $presentations,
            $comments,
            $recipients,
            new ClientPresentationReviewAudit(),
            $email
        ))->handle($this->appRequest($presentation, $user, $workspace));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(ClientPresentationEntity::STATUS_PUBLISHED, $presentation->getStatus());
        self::assertSame(ClientPresentationEntity::REVIEW_REQUESTED, $presentation->getReviewStatus());
        self::assertSame(ClientPresentationEntity::REVIEW_REQUESTED, $presentation->getMetadata()['review']['status']);
        self::assertSame('user', $presentation->getMetadata()['review']['actor_type']);
        self::assertCount(2, $email->messages);
        self::assertSame('@emails/client-presentation-review-request.twig', $email->messages[0]['template']);

        $query = [];
        parse_str((string) parse_url($email->messages[0]['data']['public_url'], PHP_URL_QUERY), $query);
        $fragment = [];
        parse_str((string) parse_url($email->messages[0]['data']['public_url'], PHP_URL_FRAGMENT), $fragment);
        self::assertArrayNotHasKey('recipient', $query);
        self::assertArrayNotHasKey('review_approved', $query);
        self::assertArrayNotHasKey('review_changes_requested', $query);
        self::assertNotEmpty($fragment['recipient'] ?? null);
        self::assertNotEmpty($fragment['review_approved'] ?? null);
        self::assertNotEmpty($fragment['review_changes_requested'] ?? null);
    }

    public function testPublicApprovalWritesAuditAndNotifiesOwnerAndClient(): void
    {
        [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $presentation->publish();
        $recipient = $this->recipient($presentation, 'Client A', 'client@example.test')->markSent();
        $reviewTokens = $recipient->issueReviewTokens();
        $recipients->add($recipient);
        $email = new ReviewWorkflowEmailService();

        $response = (new PublicClientPresentationReviewRequestHandler(
            $this->validator(),
            $presentations,
            $recipients,
            $comments,
            $this->passwordGuard(),
            new ClientPresentationPublicAccess(),
            new ClientPresentationReviewAudit(),
            $email
        ))->handle($this->publicRequest($presentation, [
            'status' => ClientPresentationEntity::REVIEW_APPROVED,
            'review_token' => $reviewTokens[ClientPresentationEntity::REVIEW_APPROVED],
            'message' => 'This should not be stored.',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(ClientPresentationEntity::REVIEW_APPROVED, $presentation->getReviewStatus());
        self::assertSame('recipient', $presentation->getMetadata()['review']['actor_type']);
        self::assertFalse($presentation->getMetadata()['review']['has_message']);
        $this->assertAuditContainsNoPiiOrSecret($presentation);
        self::assertCount(0, $comments->items);
        self::assertCount(2, $email->messages);
        self::assertSame('@emails/client-presentation-review-owner.twig', $email->messages[0]['template']);
        self::assertSame('@emails/client-presentation-review-receipt.twig', $email->messages[1]['template']);
    }

    public function testPublicChangeRequestRequiresMessage(): void
    {
        [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $presentation->publish();
        $recipient = $this->recipient($presentation, 'Client B', 'client-b@example.test')->markSent();
        $reviewTokens = $recipient->issueReviewTokens();
        $recipients->add($recipient);
        $email = new ReviewWorkflowEmailService();

        $this->expectException(ValidationException::class);

        (new PublicClientPresentationReviewRequestHandler(
            $this->validator(),
            $presentations,
            $recipients,
            $comments,
            $this->passwordGuard(),
            new ClientPresentationPublicAccess(),
            new ClientPresentationReviewAudit(),
            $email
        ))->handle($this->publicRequest($presentation, [
            'status' => ClientPresentationEntity::REVIEW_CHANGES_REQUESTED,
            'review_token' => $reviewTokens[ClientPresentationEntity::REVIEW_CHANGES_REQUESTED],
        ]));
    }

    public function testPublicChangeRequestCreatesComment(): void
    {
        [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $presentation->publish();
        $recipient = $this->recipient($presentation, 'Client B', 'client-b@example.test')->markSent();
        $reviewTokens = $recipient->issueReviewTokens();
        $recipients->add($recipient);
        $email = new ReviewWorkflowEmailService();

        $response = (new PublicClientPresentationReviewRequestHandler(
            $this->validator(),
            $presentations,
            $recipients,
            $comments,
            $this->passwordGuard(),
            new ClientPresentationPublicAccess(),
            new ClientPresentationReviewAudit(),
            $email
        ))->handle($this->publicRequest($presentation, [
            'status' => ClientPresentationEntity::REVIEW_CHANGES_REQUESTED,
            'review_token' => $reviewTokens[ClientPresentationEntity::REVIEW_CHANGES_REQUESTED],
            'message' => 'Please adjust the timeline.',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(ClientPresentationEntity::REVIEW_CHANGES_REQUESTED, $presentation->getReviewStatus());
        self::assertTrue($presentation->getMetadata()['review']['has_message']);
        self::assertArrayNotHasKey('message', $presentation->getMetadata()['review']);
        self::assertCount(1, $comments->items);
        self::assertSame('Please adjust the timeline.', $comments->items[0]->getMessage());
        self::assertCount(2, $email->messages);
    }

    public function testPublicReviewRejectsWrongPassword(): void
    {
        [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $presentation->publish();
        $presentation->setMetadata(['share' => ['password_hash' => password_hash('secret', PASSWORD_DEFAULT)]]);
        $recipient = $this->recipient($presentation, 'Client B', 'client-b@example.test')->markSent();
        $reviewTokens = $recipient->issueReviewTokens();
        $recipients->add($recipient);
        $email = new ReviewWorkflowEmailService();

        $response = (new PublicClientPresentationReviewRequestHandler(
            $this->validator(),
            $presentations,
            $recipients,
            $comments,
            $this->passwordGuard(),
            new ClientPresentationPublicAccess(),
            new ClientPresentationReviewAudit(),
            $email
        ))->handle($this->publicRequest($presentation, [
            'status' => ClientPresentationEntity::REVIEW_APPROVED,
            'review_token' => $reviewTokens[ClientPresentationEntity::REVIEW_APPROVED],
            'password' => 'wrong',
        ]));

        self::assertSame(StatusCode::FORBIDDEN->value, $response->getStatusCode());
        self::assertSame(ClientPresentationEntity::REVIEW_OPEN, $presentation->getReviewStatus());
        self::assertSame([], $email->messages);
    }

    public function testPublicReviewRejectsAbsentAndUnknownTokensUniformly(): void
    {
        $responses = [];
        foreach (['', 'not-a-real-token'] as $token) {
            [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
            $presentation->publish();
            $responses[] = $this->handleReview($presentation, $presentations, $recipients, $comments, [
                'status' => ClientPresentationEntity::REVIEW_APPROVED,
                'review_token' => $token,
            ]);
        }

        self::assertSame(StatusCode::FORBIDDEN->value, $responses[0]->getStatusCode());
        self::assertSame(StatusCode::FORBIDDEN->value, $responses[1]->getStatusCode());
        self::assertSame((string) $responses[0]->getBody(), (string) $responses[1]->getBody());
    }

    public function testPublicReviewRejectsExpiredToken(): void
    {
        [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $presentation->publish();
        $recipient = $this->recipient($presentation, 'Client A', 'client@example.test')->markSent();
        $tokens = $recipient->issueReviewTokens(new DateTimeImmutable('-1 minute'));
        $recipients->add($recipient);

        $response = $this->handleReview($presentation, $presentations, $recipients, $comments, [
            'status' => ClientPresentationEntity::REVIEW_APPROVED,
            'review_token' => $tokens[ClientPresentationEntity::REVIEW_APPROVED],
        ]);

        self::assertSame(StatusCode::FORBIDDEN->value, $response->getStatusCode());
        self::assertSame(ClientPresentationEntity::REVIEW_OPEN, $presentation->getReviewStatus());
    }

    public function testPublicReviewRejectsReplayAndOppositeDecision(): void
    {
        [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $presentation->publish();
        $recipient = $this->recipient($presentation, 'Client A', 'client@example.test')->markSent();
        $tokens = $recipient->issueReviewTokens();
        $recipients->add($recipient);

        $first = $this->handleReview($presentation, $presentations, $recipients, $comments, [
            'status' => ClientPresentationEntity::REVIEW_APPROVED,
            'review_token' => $tokens[ClientPresentationEntity::REVIEW_APPROVED],
        ]);
        $replay = $this->handleReview($presentation, $presentations, $recipients, $comments, [
            'status' => ClientPresentationEntity::REVIEW_APPROVED,
            'review_token' => $tokens[ClientPresentationEntity::REVIEW_APPROVED],
        ]);
        $opposite = $this->handleReview($presentation, $presentations, $recipients, $comments, [
            'status' => ClientPresentationEntity::REVIEW_CHANGES_REQUESTED,
            'review_token' => $tokens[ClientPresentationEntity::REVIEW_CHANGES_REQUESTED],
            'message' => 'A late opposite decision.',
        ]);

        self::assertSame(200, $first->getStatusCode());
        self::assertSame(StatusCode::FORBIDDEN->value, $replay->getStatusCode());
        self::assertSame(StatusCode::FORBIDDEN->value, $opposite->getStatusCode());
        self::assertSame((string) $replay->getBody(), (string) $opposite->getBody());
        self::assertSame(ClientPresentationEntity::REVIEW_APPROVED, $presentation->getReviewStatus());
    }

    public function testPublicReviewTokenIsBoundToActionAndPresentation(): void
    {
        [$firstPresentation] = $this->fixture();
        $firstPresentation->publish();
        $recipient = $this->recipient($firstPresentation, 'Client A', 'client@example.test')->markSent();
        $tokens = $recipient->issueReviewTokens();

        [$secondPresentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $secondPresentation->publish();
        $recipients->add($recipient);

        $wrongPresentation = $this->handleReview(
            $secondPresentation,
            $presentations,
            $recipients,
            $comments,
            [
                'status' => ClientPresentationEntity::REVIEW_APPROVED,
                'review_token' => $tokens[ClientPresentationEntity::REVIEW_APPROVED],
            ]
        );
        $wrongAction = $this->handleReview(
            $firstPresentation,
            (new ReviewWorkflowPresentationRepository())->add($firstPresentation),
            (new ReviewWorkflowRecipientRepository())->add($recipient),
            new ReviewWorkflowCommentRepository(),
            [
                'status' => ClientPresentationEntity::REVIEW_CHANGES_REQUESTED,
                'review_token' => $tokens[ClientPresentationEntity::REVIEW_APPROVED],
                'message' => 'Wrong capability.',
            ]
        );

        self::assertSame(StatusCode::FORBIDDEN->value, $wrongPresentation->getStatusCode());
        self::assertSame(StatusCode::FORBIDDEN->value, $wrongAction->getStatusCode());
        self::assertSame((string) $wrongPresentation->getBody(), (string) $wrongAction->getBody());
    }

    public function testPublicReviewRejectsIdentityOverrideWithoutConsumingToken(): void
    {
        [$presentation, , , $presentations, $recipients, $comments] = $this->fixture();
        $presentation->publish();
        $recipient = $this->recipient($presentation, 'Client A', 'client@example.test')->markSent();
        $tokens = $recipient->issueReviewTokens();
        $recipients->add($recipient);

        try {
            $this->handleReview($presentation, $presentations, $recipients, $comments, [
                'status' => ClientPresentationEntity::REVIEW_APPROVED,
                'review_token' => $tokens[ClientPresentationEntity::REVIEW_APPROVED],
                'name' => 'Impostor',
                'email' => 'impostor@example.test',
            ]);
            self::fail('An arbitrary review identity must be rejected.');
        } catch (ValidationException $exception) {
            self::assertSame('email', $exception->getParam());
        }

        self::assertNull($recipient->getReviewTokenConsumedAt());
        self::assertSame(ClientPresentationEntity::REVIEW_OPEN, $presentation->getReviewStatus());
    }

    public function testRecipientAndReviewCapabilitiesAreStoredAsDigestsWithBoundedTtl(): void
    {
        [$presentation] = $this->fixture();
        $presentation->setExpiresAt(new DateTimeImmutable('+1 hour'));
        $recipient = $this->recipient($presentation, 'Client A', 'client@example.test');
        $recipientToken = (string) $recipient->getIssuedToken();
        $reviewTokens = $recipient->issueReviewTokens();

        $tokenDigest = new \ReflectionProperty($recipient, 'tokenDigest');
        $approvedDigest = new \ReflectionProperty($recipient, 'reviewApprovedTokenDigest');
        $changesDigest = new \ReflectionProperty($recipient, 'reviewChangesTokenDigest');

        self::assertSame(hash('sha256', $recipientToken), $tokenDigest->getValue($recipient));
        self::assertSame(
            hash('sha256', $reviewTokens[ClientPresentationEntity::REVIEW_APPROVED]),
            $approvedDigest->getValue($recipient)
        );
        self::assertSame(
            hash('sha256', $reviewTokens[ClientPresentationEntity::REVIEW_CHANGES_REQUESTED]),
            $changesDigest->getValue($recipient)
        );
        self::assertLessThanOrEqual($presentation->getExpiresAt(), $recipient->getReviewTokenExpiresAt());
    }

    public function testPublicCommentEndpointCannotMutateReviewStatus(): void
    {
        $path = dirname(__DIR__, 3)
            . '/src/Presentation/RequestHandlers/Api/PublicClientPresentationCommentRequestHandler.php';
        $source = file_get_contents($path) ?: '';

        self::assertStringNotContainsString('setReviewStatus', $source);
        self::assertStringNotContainsString("['review_status']", $source);
    }

    public function testPublicReviewUiUsesOnlyActionCapabilitiesForMutations(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 3) . '/resources/assets/js/client-presentation-public.js'
        ) ?: '';
        $start = strpos($source, 'function renderReviewPanel');
        $end = strpos($source, 'function renderLocked', $start ?: 0);
        $reviewPanel = $start === false || $end === false ? '' : substr($source, $start, $end - $start);

        self::assertStringContainsString('name="review_token"', $reviewPanel);
        self::assertStringContainsString('reviewTokens.approved', $reviewPanel);
        self::assertStringContainsString('reviewTokens.changes_requested', $reviewPanel);
        self::assertStringNotContainsString('name="email"', $reviewPanel);
        self::assertStringNotContainsString('name="name"', $reviewPanel);
        self::assertStringContainsString('takeInvitationFromFragment', $source);
        self::assertStringContainsString('window.history.replaceState', $source);
        self::assertStringNotContainsString('localStorage', $source);
    }

    public function testInMemoryRecipientTokenStillAttributesSectionOpen(): void
    {
        [$presentation, , , $presentations, $recipients] = $this->fixture();
        $presentation->publish();
        $recipient = $this->recipient($presentation, 'Client A', 'client@example.test')->markSent();
        $recipientToken = (string) $recipient->getIssuedToken();
        $recipients->add($recipient);
        $request = (new ServerRequest([], [], 'https://avatawork.test/api/public/presentations/token/events'))
            ->withParsedBody([
                'block_ids' => ['intro'],
                'recipient_token' => $recipientToken,
            ])
            ->withAttribute('token', (string) $presentation->getPublicToken());

        $response = (new PublicClientPresentationEventRequestHandler(
            $this->validator(),
            $presentations,
            $recipients,
            $this->passwordGuard(),
            new ClientPresentationPublicAccess()
        ))->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($recipient->getOpenedAt());
    }

    private function handleReview(
        ClientPresentationEntity $presentation,
        ReviewWorkflowPresentationRepository $presentations,
        ReviewWorkflowRecipientRepository $recipients,
        ReviewWorkflowCommentRepository $comments,
        array $payload
    ): \Psr\Http\Message\ResponseInterface {
        return (new PublicClientPresentationReviewRequestHandler(
            $this->validator(),
            $presentations,
            $recipients,
            $comments,
            $this->passwordGuard(),
            new ClientPresentationPublicAccess(),
            new ClientPresentationReviewAudit(),
            new ReviewWorkflowEmailService()
        ))->handle($this->publicRequest($presentation, $payload));
    }

    private function assertAuditContainsNoPiiOrSecret(ClientPresentationEntity $presentation): void
    {
        $forbiddenKeys = [
            'actor_name',
            'actor_email',
            'recipient_token',
            'review_token',
            'token',
            'digest',
            'email',
            'name',
            'message',
        ];
        $pending = [$presentation->getMetadata()['review'] ?? []];

        while ($pending !== []) {
            $entry = array_pop($pending);
            if (!is_array($entry)) {
                continue;
            }

            foreach ($entry as $key => $value) {
                self::assertNotContains((string) $key, $forbiddenKeys);
                if (is_array($value)) {
                    $pending[] = $value;
                }
            }
        }
    }

    /** @return array<int, mixed> */
    private function fixture(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::PROJECT, 'Client project', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Client deck', [
            'blocks' => [[
                'id' => 'intro',
                'type' => 'header',
                'data' => ['text' => 'Client deck', 'level' => 1],
            ]],
        ]);

        return [
            $presentation,
            $user,
            $workspace,
            (new ReviewWorkflowPresentationRepository())->add($presentation),
            new ReviewWorkflowRecipientRepository(),
            new ReviewWorkflowCommentRepository(),
        ];
    }

    private function recipient(
        ClientPresentationEntity $presentation,
        string $name,
        string $email
    ): ClientPresentationRecipientEntity {
        return new ClientPresentationRecipientEntity($presentation, $name, $email);
    }

    private function appRequest(
        ClientPresentationEntity $presentation,
        UserEntity $user,
        WorkspaceEntity $workspace
    ): ServerRequest {
        $uri = 'https://avatawork.test/api/presentations/'
            . (string) $presentation->getId()
            . '/review-request';

        return (new ServerRequest([], [], $uri))
            ->withAttribute('id', (string) $presentation->getId())
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute(WorkspaceEntity::class, $workspace);
    }

    private function publicRequest(ClientPresentationEntity $presentation, array $body): ServerRequest
    {
        return (new ServerRequest([], [], 'https://avatawork.test/p/' . $presentation->getPublicToken()))
            ->withParsedBody($body)
            ->withAttribute('token', (string) $presentation->getPublicToken());
    }

    private function validator(): Validator
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return $validator;
    }

    private function passwordGuard(): \Presentation\Security\ClientPresentationPasswordGuard
    {
        $connection = $this->createStub(\Doctrine\DBAL\Connection::class);
        $connection->method('fetchOne')->willReturn(0);
        $connection->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\MySQLPlatform());
        $entityManager = $this->createStub(\Doctrine\ORM\EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        return new \Presentation\Security\ClientPresentationPasswordGuard(
            new \Shared\Infrastructure\Security\PersistentRateLimiter($entityManager, 'test-key')
        );
    }
}

final class ReviewWorkflowEmailService extends EmailService
{
    public array $messages = [];

    public function __construct()
    {
    }

    public function sendTemplate(
        string|array $to,
        ?string $template = null,
        ?array $data = null,
        ?array $attachments = null
    ): void {
        $this->messages[] = compact('to', 'template', 'data', 'attachments');
    }
}

final class ReviewWorkflowPresentationRepository implements ClientPresentationRepositoryInterface
{
    /** @var ClientPresentationEntity[] */
    private array $items = [];

    public function add(ClientPresentationEntity $presentation): static
    {
        $this->items[] = $presentation;
        return $this;
    }

    public function remove(ClientPresentationEntity $presentation): static
    {
        return $this;
    }

    public function ofId(Id $id): ClientPresentationEntity
    {
        foreach ($this->items as $item) {
            if ($item->getId()->equals($id)) {
                return $item;
            }
        }

        throw new ClientPresentationNotFoundException($id);
    }

    public function ofPublicToken(string $token): ClientPresentationEntity
    {
        foreach ($this->items as $item) {
            if ($item->getPublicToken() === $token) {
                return $item;
            }
        }

        throw new ClientPresentationNotFoundException($token);
    }

    public function filterByWorkspace(WorkspaceEntity $workspace): static
    {
        return $this;
    }

    public function filterByUser(UserEntity $user): static
    {
        return $this;
    }

    public function filterByFolder(WorkFolderEntity $folder): static
    {
        return $this;
    }

    public function filterByStatus(string $status): static
    {
        return $this;
    }

    public function sortByUpdated(SortDirection $dir): static
    {
        return $this;
    }

    public function sortByCreated(SortDirection $dir): static
    {
        return $this;
    }

    public function getIterator(): \Iterator
    {
        return new ArrayIterator($this->items);
    }

    public function slice(int $start, int $size = 20): static
    {
        return $this;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}

final class ReviewWorkflowRecipientRepository implements ClientPresentationRecipientRepositoryInterface
{
    /** @var ClientPresentationRecipientEntity[] */
    private array $items = [];
    private ?ClientPresentationEntity $presentation = null;

    public function add(ClientPresentationRecipientEntity $recipient): static
    {
        $this->items[] = $recipient;
        return $this;
    }

    public function remove(ClientPresentationRecipientEntity $recipient): static
    {
        return $this;
    }

    public function ofId(Id $id): ClientPresentationRecipientEntity
    {
        foreach ($this->items as $item) {
            if ($item->getId()->equals($id)) {
                return $item;
            }
        }

        throw new ClientPresentationRecipientNotFoundException($id);
    }

    public function ofToken(string $token): ClientPresentationRecipientEntity
    {
        foreach ($this->items as $item) {
            if ($item->matchesToken($token)) {
                return $item;
            }
        }

        throw new ClientPresentationRecipientNotFoundException($token);
    }

    public function ofReviewToken(string $token, string $action): ClientPresentationRecipientEntity
    {
        foreach ($this->items as $item) {
            if ($item->matchesReviewToken($token, $action)) {
                return $item;
            }
        }

        throw new ClientPresentationRecipientNotFoundException($token);
    }

    public function filterByPresentation(ClientPresentationEntity $presentation): static
    {
        $this->presentation = $presentation;
        return $this;
    }

    public function getIterator(): \Iterator
    {
        return new ArrayIterator(array_values(array_filter(
            $this->items,
            fn (ClientPresentationRecipientEntity $recipient): bool => !$this->presentation
                || $recipient->getPresentation()->getId()->equals($this->presentation->getId())
        )));
    }

    public function slice(int $start, int $size = 20): static
    {
        return $this;
    }

    public function count(): int
    {
        return iterator_count($this->getIterator());
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}

final class ReviewWorkflowCommentRepository implements ClientPresentationCommentRepositoryInterface
{
    /** @var ClientPresentationCommentEntity[] */
    public array $items = [];
    private ?ClientPresentationEntity $presentation = null;
    private ?string $status = null;

    public function add(ClientPresentationCommentEntity $comment): static
    {
        $this->items[] = $comment;
        return $this;
    }

    public function remove(ClientPresentationCommentEntity $comment): static
    {
        return $this;
    }

    public function ofId(Id $id): ClientPresentationCommentEntity
    {
        foreach ($this->items as $item) {
            if ($item->getId()->equals($id)) {
                return $item;
            }
        }

        throw new ClientPresentationCommentNotFoundException($id);
    }

    public function filterByPresentation(ClientPresentationEntity $presentation): static
    {
        $this->presentation = $presentation;
        return $this;
    }

    public function filterByStatus(string $status): static
    {
        $this->status = $status;
        return $this;
    }

    public function sortByCreated(SortDirection $dir): static
    {
        return $this;
    }

    public function getIterator(): \Iterator
    {
        return new ArrayIterator(array_values(array_filter(
            $this->items,
            fn (ClientPresentationCommentEntity $comment): bool => (!$this->presentation
                || $comment->getPresentation()->getId()->equals($this->presentation->getId()))
                && (!$this->status || $comment->getStatus() === $this->status)
        )));
    }

    public function slice(int $start, int $size = 20): static
    {
        return $this;
    }

    public function count(): int
    {
        return iterator_count($this->getIterator());
    }

    public function flush(): void
    {
    }

    public function setMaxResults(MaxResults $maxResults): static
    {
        return $this;
    }
}
