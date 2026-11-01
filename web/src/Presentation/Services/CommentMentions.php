<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Domain\Entities\DocumentEntity;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Security\CanonicalPublicUrl;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use User\Domain\Entities\UserEntity;

/**
 * « @First Last » in a comment of a document (e21): who may be named — the
 * workspace's people who can read the document —, and telling those named,
 * in their bell and by e-mail, with a link that opens the thread.
 */
final class CommentMentions
{
    public function __construct(
        private LibraryItemAccessControl $access,
        private Notifications $notifications,
        private EmailService $email,
        private CanonicalPublicUrl $urls,
        private LocaleTranslator $locales,
    ) {
    }

    /** @return list<UserEntity> the workspace's people who can read the document, but `$except` */
    public function people(DocumentEntity $document, ?UserEntity $except = null): array
    {
        $workspace = $document->getWorkspace();
        $people = [(string) $workspace->getOwner()->getId() => $workspace->getOwner()];
        foreach ($workspace->getUsers() as $member) {
            $people[(string) $member->getId()] = $member;
        }

        return array_values(array_filter(
            $people,
            fn (UserEntity $person): bool => (!$except || !$person->getId()->equals($except->getId()))
                && $this->access->isGranted(Permission::LIBRARY_ITEM_READ, $person, $document)
        ));
    }

    public static function name(UserEntity $person): string
    {
        return trim($person->getFirstName()->value . ' ' . $person->getLastName()->value);
    }

    /** @return list<UserEntity> those `$text` names, as « @First Last » */
    public function named(DocumentEntity $document, UserEntity $author, string $text): array
    {
        $text = mb_strtolower($text);

        return array_values(array_filter(
            $this->people($document, $author),
            static fn (UserEntity $person): bool => self::name($person) !== ''
                && preg_match('/(^|\s)@' . preg_quote(mb_strtolower(self::name($person)), '/') . '(?![\p{L}\p{N}])/u', $text) === 1
        ));
    }

    /** Tells each person named; a failure to send is logged, never the comment's. */
    public function notify(DocumentEntity $document, UserEntity $author, string $text, string $commentId): void
    {
        $title = trim((string) ($document->getTitle()->value ?? ''));
        $page = '/app/editor/' . $document->getId();
        $fragment = 'comment-' . rawurlencode($commentId);
        $path = $page . '#' . $fragment;

        foreach ($this->named($document, $author, $text) as $person) {
            $locale = $person->getLanguage()->value;
            $line = $this->locales->within($locale, fn (): string => __(':name mentioned you in “:title”', [
                ':name' => self::name($author),
                ':title' => $title !== '' ? $title : __('Untitled document'),
            ]));

            $this->notifications->notify((string) $person->getId(), (string) $document->getWorkspace()->getId(), 'mention', $line, $path, $text);

            try {
                $this->email->sendTemplate($person->requireContactEmail()->value, '@emails/comment-mention.twig', [
                    'locale' => $locale,
                    'line' => $line,
                    'text' => $text,
                    'url' => $this->urls->forPath($page, $fragment),
                ]);
            } catch (\Throwable $error) {
                error_log('mention e-mail: ' . $error->getMessage());
            }
        }
    }
}
