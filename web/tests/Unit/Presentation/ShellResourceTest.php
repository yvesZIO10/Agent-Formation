<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Resources\Shell\UserShellResource;
use Presentation\Resources\Shell\WorkspaceSelectorResource;
use Tests\Support\Fixtures;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\Name;

final class ShellResourceTest extends TestCase
{
    public function testUserShellContainsOnlyNavigationIdentityAndPreferences(): void
    {
        [$user] = Fixtures::userAndWorkspace();

        $payload = (new UserShellResource($user))->jsonSerialize();

        self::assertSame(
            [
                'id',
                'first_name',
                'last_name',
                'name',
                'email',
                'avatar',
                'role',
                'language',
                'is_email_verified',
                'preferences',
                'workspace_cap',
            ],
            array_keys($payload),
        );
        self::assertArrayNotHasKey('api_key', $payload);
        self::assertArrayNotHasKey('affiliate', $payload);
        self::assertArrayNotHasKey('workspaces', $payload);
        self::assertArrayNotHasKey('workspace', $payload);
    }

    public function testWorkspaceSelectorUsesTheMinimalStableContract(): void
    {
        [$user, $workspace] = Fixtures::userAndWorkspace();

        $payload = (new WorkspaceSelectorResource($user))->jsonSerialize();

        self::assertSame(1, $payload['owned_count']);
        self::assertSame(
            [
                'id' => (string) $workspace->getId(),
                'name' => $workspace->getName()->value,
                'role' => 'owner',
            ],
            $payload['data'][0],
        );
    }

    public function testWorkspaceSelectorIsReadableByTwigWithOwnedAndMemberWorkspaces(): void
    {
        [$owner, $firstOwned] = Fixtures::userAndWorkspace();
        $secondOwned = $owner->createWorkspace(new Name('Second owned'));

        [, $memberWorkspace] = Fixtures::userAndWorkspace();
        $memberWorkspace->setName(new Name('Member workspace'));

        $user = $this->createMock(UserEntity::class);
        $user->method('getOwnedWorkspaces')->willReturn(new \ArrayIterator([
            $firstOwned,
            $secondOwned,
        ]));
        $user->method('getWorkspaces')->willReturn(new \ArrayIterator([
            $firstOwned,
            $memberWorkspace,
        ]));

        $resource = new WorkspaceSelectorResource($user);
        $payload = $resource->jsonSerialize();

        self::assertSame(2, $payload['owned_count']);
        self::assertSame(
            [
                [(string) $firstOwned->getId(), 'Personal', 'owner'],
                [(string) $secondOwned->getId(), 'Second owned', 'owner'],
                [(string) $memberWorkspace->getId(), 'Member workspace', 'member'],
            ],
            array_map(
                static fn (array $workspace): array => [
                    $workspace['id'],
                    $workspace['name'],
                    $workspace['role'],
                ],
                $payload['data'],
            ),
        );

        $twig = new Environment(new ArrayLoader([
            'selector' => <<<'TWIG'
{% for ws in workspace_selector.data|default([]) %}{{ ws.name }}:{{ ws.role }};{% endfor %}|{{ workspace_selector.owned_count|default(0) }}
TWIG,
        ]));

        self::assertSame(
            'Personal:owner;Second owned:owner;Member workspace:member;|2',
            trim($twig->render('selector', ['workspace_selector' => $resource])),
        );
    }
}
