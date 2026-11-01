<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use ArrayIterator;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Api\ClientPresentations\PublishClientPresentationRequestHandler;
use Presentation\RequestHandlers\Api\ClientPresentations\UpdateClientPresentationShareOptionsRequestHandler;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ClientPresentationShareOptionsTest extends TestCase
{
    public function testShareOptionsRejectsPasswordProtectionWithoutPassword(): void
    {
        [$presentation, $user, $workspace, $presentations] = $this->presentationFixture();

        $request = $this->request($presentation, $user, $workspace, [
            'password_enabled' => true,
            'password' => '',
        ]);

        try {
            (new UpdateClientPresentationShareOptionsRequestHandler(
                $this->validator(),
                $presentations,
                $this->emptyComments(),
                $this->emptyRecipients()
            ))->handle($request);
        } catch (ValidationException $exception) {
            self::assertSame('password', $exception->getParam());
            self::assertSame('A password is required to protect the presentation.', $exception->getMessage());
            return;
        }

        self::fail('Expected password validation to reject unprotected share options.');
    }

    public function testPublishRejectsPasswordProtectionWithoutPassword(): void
    {
        [$presentation, $user, $workspace, $presentations] = $this->presentationFixture();

        $request = $this->request($presentation, $user, $workspace, [
            'password_enabled' => true,
            'password' => '',
        ]);

        try {
            (new PublishClientPresentationRequestHandler(
                $this->validator(),
                $presentations,
                $this->emptyComments(),
                $this->emptyRecipients()
            ))->handle($request);
        } catch (ValidationException $exception) {
            self::assertSame('password', $exception->getParam());
            self::assertSame('A password is required to protect the presentation.', $exception->getMessage());
            return;
        }

        self::fail('Expected password validation to reject public link publication.');
    }

    public function testShareOptionsKeepExistingPasswordWhenPasswordFieldIsBlank(): void
    {
        [$presentation, $user, $workspace, $presentations] = $this->presentationFixture();
        $presentation->setMetadata([
            'share' => [
                'password_hash' => 'stored-hash',
            ],
        ]);

        $request = $this->request($presentation, $user, $workspace, [
            'password_enabled' => true,
            'password' => '',
            'branding_title' => 'Agence X',
        ]);

        $response = (new UpdateClientPresentationShareOptionsRequestHandler(
            $this->validator(),
            $presentations,
            $this->emptyComments(),
            $this->emptyRecipients()
        ))->handle($request);

        $share = $presentation->getMetadata()['share'] ?? [];
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('stored-hash', $share['password_hash'] ?? null);
        self::assertSame('Agence X', $share['branding_title'] ?? null);
        self::assertTrue($payload['share_options']['password_enabled'] ?? false);
    }

    /**
     * @return array{0:ClientPresentationEntity,1:UserEntity,2:WorkspaceEntity,3:ShareOptionsClientPresentationRepository}
     */
    private function presentationFixture(): array
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Agence X', $user);
        $presentation = new ClientPresentationEntity($workspace, $user, $folder, 'Présentation - Agence X');
        $presentations = (new ShareOptionsClientPresentationRepository())->add($presentation);

        return [$presentation, $user, $workspace, $presentations];
    }

    private function request(
        ClientPresentationEntity $presentation,
        UserEntity $user,
        WorkspaceEntity $workspace,
        array $body
    ): ServerRequest {
        return (new ServerRequest())
            ->withParsedBody($body)
            ->withAttribute(WorkspaceEntity::class, $workspace)
            ->withAttribute(UserEntity::class, $user)
            ->withAttribute('id', (string) $presentation->getId());
    }

    private function validator(): Validator
    {
        $validator = $this->createMock(Validator::class);
        $validator->expects(self::once())->method('validateRequest');

        return $validator;
    }

    private function emptyComments(): ClientPresentationCommentRepositoryInterface
    {
        $comments = $this->createMock(ClientPresentationCommentRepositoryInterface::class);
        $comments->method('filterByPresentation')->willReturnSelf();
        $comments->method('sortByCreated')->willReturnSelf();
        $comments->method('getIterator')->willReturn(new ArrayIterator([]));

        return $comments;
    }

    private function emptyRecipients(): ClientPresentationRecipientRepositoryInterface
    {
        $recipients = $this->createMock(ClientPresentationRecipientRepositoryInterface::class);
        $recipients->method('filterByPresentation')->willReturnSelf();
        $recipients->method('getIterator')->willReturn(new ArrayIterator([]));

        return $recipients;
    }
}

final class ShareOptionsClientPresentationRepository implements ClientPresentationRepositoryInterface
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
        return new ArrayIterator([]);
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
