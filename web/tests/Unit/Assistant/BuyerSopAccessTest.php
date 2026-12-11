<?php

declare(strict_types=1);

namespace Tests\Unit\Assistant;

use Assistant\Application\OrganizationRoles;
use Assistant\Application\SopStudio;
use Assistant\Application\WorkspaceKnowledge;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Workspace\Domain\ValueObjects\Name;

/** A marketplace buyer reaches the company's learning space, never its internal processes (SOPs). */
final class BuyerSopAccessTest extends TestCase
{
    private const SOP = '019a0000-0000-7000-8000-000000000001';

    public function testSomeoneWithoutARoleInTheCompanyReadsNoProcess(): void
    {
        $owner = new UserEntity(new Email('owner@acme.test'), new FirstName('Owner'), new LastName('Test'));
        $ws = $owner->createWorkspace(new Name('Acme'));
        $buyer = new UserEntity(new Email('buyer@client.test'), new FirstName('Buyer'), new LastName('Test'));
        // Each answer below comes before any database read: none is needed to refuse.
        $roles = (new ReflectionClass(OrganizationRoles::class))->newInstanceWithoutConstructor();

        self::assertSame('none', $roles->resolveSopAccess($ws, $buyer, self::SOP, null, null, true, 3), 'even published for learners');
        self::assertSame('manage', $roles->resolveSopAccess($ws, $owner, self::SOP, 'owner', null, true, 3));
        self::assertSame([], (new ReflectionClass(SopStudio::class))->newInstanceWithoutConstructor()->listAccessibleSops($ws, $buyer, null));

        $this->expectException(RuntimeException::class);
        (new ReflectionClass(WorkspaceKnowledge::class))->newInstanceWithoutConstructor()->getLearnerSop($ws, self::SOP, null);
    }
}
