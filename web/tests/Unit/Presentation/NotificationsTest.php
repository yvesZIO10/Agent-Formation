<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\Security\CanonicalPublicUrl;
use Presentation\Services\CommentMentions;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/** The bell (e21): a person's own lines, read or not; and who « @First Last » names in a comment. */
final class NotificationsTest extends TestCase
{
    public function testAPersonSeesOnlyTheirOwnLinesInTheirWorkspaceAndReadsThem(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        Notifications::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) {
            $db->executeStatement($sql);
        }

        $notifications = new Notifications($db);
        $yves = '019f50c7-4ab0-728f-89c8-e40e3ca7cd57';
        $mia = '019f50c7-4ab0-728f-89c8-e40e3ca7cd58';
        $agency = '019f50c7-4ab0-728f-89c8-e40e3ca7cd59';
        $other = '019f50c7-4ab0-728f-89c8-e40e3ca7cd5a';

        $notifications->notify($yves, $agency, 'mention', 'Mia vous a mentionné dans « Brief »', '/app/editor/x#comment-1', 'Tu valides ?');
        $notifications->notify($yves, $agency, 'routine', 'Votre routine « Veille » : livrée.', '/app/routines');
        $notifications->notify($mia, $agency, 'mention', 'Pour Mia', '/app/editor/x');
        $notifications->notify($yves, $other, 'watch', 'Autre espace', '/app/routines');

        self::assertSame(2, $notifications->unread($yves, $agency));
        $lines = $notifications->latest($yves, $agency);
        self::assertSame(['Votre routine « Veille » : livrée.', 'Mia vous a mentionné dans « Brief »'], array_column($lines, 'title'));
        self::assertSame('Tu valides ?', $lines[1]['body']);

        $notifications->markRead($yves, $agency, [$lines[1]['id'], 'pas-un-id']);
        self::assertSame(1, $notifications->unread($yves, $agency));
        // Another person's line is not theirs to read.
        $notifications->markRead($yves, $agency, array_column($notifications->latest($mia, $agency), 'id'));
        self::assertSame(1, $notifications->unread($mia, $agency));

        $notifications->markRead($yves, $agency);
        self::assertSame(0, $notifications->unread($yves, $agency));
        self::assertSame(1, $notifications->unread($yves, $other));
    }

    public function testACommentNamesTheReadersByTheirFullNameButNeverItsAuthor(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $mia = new UserEntity(new Email('mia@example.test'), new FirstName('Mia'), new LastName('Kouassi'));
        $workspace->addUser($mia);
        $mia->setCurrentWorkspace($workspace);
        $document = Fixtures::document($workspace, $owner, 'Brief');
        $document->setVisibility(\Ai\Domain\ValueObjects\Visibility::WORKSPACE);

        // Only the rights are used to name: the senders stay unbuilt.
        $unbuilt = fn (string $class): object => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $mentions = new CommentMentions(
            new LibraryItemAccessControl($this->createMock(Dispatcher::class)),
            $unbuilt(Notifications::class),
            $unbuilt(EmailService::class),
            $unbuilt(CanonicalPublicUrl::class),
            $unbuilt(LocaleTranslator::class),
        );
        $named = fn (string $text, UserEntity $author): array => array_map(
            fn (UserEntity $person): string => CommentMentions::name($person),
            $mentions->named($document, $author, $text)
        );

        self::assertSame(['Mia Kouassi'], $named('@mia kouassi tu valides ?', $owner));
        self::assertSame([], $named('@Mia Kouassie, pas elle', $owner));
        self::assertSame([], $named('mia.kouassi@agence.ci', $owner));
        self::assertSame([], $named('@Mia Kouassi', $mia));
    }
}
