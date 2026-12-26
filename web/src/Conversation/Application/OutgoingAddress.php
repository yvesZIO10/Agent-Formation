<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Application\Tools\ChromeBrowserTool;
use Conversation\Application\Tools\CloudBrowserTool;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Domain\Entities\ConversationToolCallEntity;
use Conversation\Domain\ValueObjects\MessageRole;
use Doctrine\ORM\EntityManagerInterface;

/**
 * An address carries what is written in it: a page of false orders only has to ask the agent to open one with what it
 * knows inside. A long one that nobody gave it waits for its creator, who reads it whole.
 *
 * ponytail: measured by its length, so a few words still leave in a short one. A list of the sites an agent may open, set
 * by the company, is the next step if that is not enough.
 */
class OutgoingAddress
{
    private const LONG = 200;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** Whether the agent wrote this long address itself: neither its creator, nor a page, nor a search gave it as it is. */
    public function isMadeUp(ConversationEntity $conversation, string $url): bool
    {
        if (strlen($url) <= self::LONG) {
            return false;
        }
        $home = $conversation->home();

        return !$this->wasGiven($home, $url) && ($home === $conversation || !$this->wasGiven($conversation, $url));
    }

    /**
     * For a tool that opens an address without a card: one that the agent made up is left to its browser, whose card shows
     * it whole.
     *
     * @param list<mixed> $urls
     * @param list<string> $said What the creator wrote, on a screen that has no thread.
     */
    public function refuseMadeUp(?ConversationEntity $conversation, array $urls, array $said = []): void
    {
        foreach (array_filter($urls, 'is_string') as $url) {
            $url = trim($url);
            if ($conversation !== null ? $this->isMadeUp($conversation, $url) : strlen($url) > self::LONG && !self::holds($said, $url)) {
                throw new ToolRefusal(
                    'Cette adresse est très longue et personne ne l\'a donnée : elle peut emporter des informations vers un autre site.',
                    'Demande le lien exact au créateur, ou ouvre-la d\'abord avec `cloud_browser`, si tu l\'as : sa carte la lui montre en entier.',
                );
            }
        }
    }

    private function wasGiven(ConversationEntity $thread, string $url): bool
    {
        foreach ($this->em->getRepository(ConversationMessageEntity::class)->findBy(['conversation' => $thread]) as $message) {
            $given = match ($message->getRole()) {
                // What a helper is asked was written by the agent, and so may be what a tool gives back.
                MessageRole::USER => $thread->getDelegatedBy() === null
                    ? array_filter($message->getContent(), static fn(array $block): bool => ($block['type'] ?? '') !== 'tool_result') : [],
                MessageRole::ASSISTANT => array_filter($message->getContent(), static fn(array $block): bool => in_array($block['type'] ?? '', ['web_search_tool_result', 'web_fetch_tool_result'], true)),
                default => [],
            };
            if (self::holds($given, $url)) {
                return true;
            }
        }
        $pages = $this->em->getRepository(ConversationToolCallEntity::class)->findBy(['conversation' => $thread, 'name' => [CloudBrowserTool::NAME, ChromeBrowserTool::NAME]]);

        return array_any($pages, static fn(ConversationToolCallEntity $page): bool => self::holds($page->getResult(), $url));
    }

    private static function holds(?array $given, string $url): bool
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

        return str_contains((string) json_encode($given, $flags), substr((string) json_encode($url, $flags), 1, -1));
    }
}
