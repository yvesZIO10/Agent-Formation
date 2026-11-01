<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Composio\Application\ComposioActionKind;
use PHPUnit\Framework\TestCase;

/**
 * Composio publishes no read/write flag, so the verb in the slug decides.
 * What this test really pins is the direction of the doubt.
 */
final class ComposioActionKindTest extends TestCase
{
    /** @dataProvider readingActions */
    public function testAnObservingVerbReads(string $slug): void
    {
        $this->assertTrue((new ComposioActionKind())->isReadOnly($slug), $slug);
    }

    /** @dataProvider writingActions */
    public function testEverythingElseCountsAsWriting(string $slug): void
    {
        $this->assertFalse((new ComposioActionKind())->isReadOnly($slug), $slug);
    }

    /**
     * The tag below is what backend.composio.dev really returns:
     * NOTION_QUERY_DATABASE is tagged read-only, while the verb heuristic
     * refuses it because « QUERY » is not in its list. Composio's own word
     * wins over the guess.
     */
    public function testComposioOwnStatementBeatsTheGuess(): void
    {
        $kind = new ComposioActionKind();

        $this->assertFalse($kind->isReadOnly('NOTION_QUERY_DATABASE'), 'La devinette seule refuse.');
        $this->assertTrue($kind->isReadOnly('NOTION_QUERY_DATABASE', true));
    }

    public function testComposioCanAlsoSayAnActionWrites(): void
    {
        $kind = new ComposioActionKind();

        $this->assertTrue($kind->isReadOnly('GMAIL_FETCH_EMAILS'));
        $this->assertFalse($kind->isReadOnly('GMAIL_FETCH_EMAILS', false));
    }

    /** Saying nothing is not saying « it writes » : the guess still decides. */
    public function testSilenceFallsBackToTheGuess(): void
    {
        $kind = new ComposioActionKind();

        $this->assertTrue($kind->isReadOnly('GMAIL_FETCH_EMAILS', null));
        $this->assertFalse($kind->isReadOnly('GMAIL_SEND_EMAIL', null));
    }

    /** An operator overrules everyone, Composio included. */
    public function testAnOperatorOverrulesComposio(): void
    {
        $kind = new ComposioActionKind(['GMAIL_GET_CONTACTS' => 'write']);

        $this->assertFalse($kind->isReadOnly('GMAIL_GET_CONTACTS', true));
    }

    public function testAnOperatorCanCorrectTheGuess(): void
    {
        $kind = new ComposioActionKind(['GMAIL_TRIAGE_INBOX' => 'read']);

        $this->assertTrue($kind->isReadOnly('GMAIL_TRIAGE_INBOX'));
        $this->assertTrue($kind->isReadOnly('gmail_triage_inbox'), 'The case is not the point.');
    }

    public function testAnOperatorCanAlsoTightenTheGuess(): void
    {
        $kind = new ComposioActionKind(['GMAIL_FETCH_EMAILS' => 'write']);

        $this->assertFalse($kind->isReadOnly('GMAIL_FETCH_EMAILS'));
    }

    /** A typo must never be the thing that opens an action. */
    public function testAnUnreadableCorrectionKeepsTheActionOnTheWritingSide(): void
    {
        $kind = new ComposioActionKind(['GMAIL_TRIAGE_INBOX' => 'raed']);

        $this->assertFalse($kind->isReadOnly('GMAIL_TRIAGE_INBOX'));
    }

    public function testACorrectionOnlyAffectsTheActionItNames(): void
    {
        $kind = new ComposioActionKind(['GMAIL_TRIAGE_INBOX' => 'read']);

        $this->assertFalse($kind->isReadOnly('GMAIL_SEND_EMAIL'));
    }

    /** @return iterable<array{string}> */
    public static function readingActions(): iterable
    {
        yield ['GMAIL_FETCH_EMAILS'];
        yield ['GMAIL_LIST_LABELS'];
        yield ['GITHUB_GET_A_REPOSITORY'];
        yield ['NOTION_SEARCH_PAGES'];
        yield ['SLACK_LIST_CHANNELS'];
    }

    /** @return iterable<array{string}> */
    public static function writingActions(): iterable
    {
        yield ['GMAIL_SEND_EMAIL'];
        yield ['GITHUB_CREATE_AN_ISSUE'];
        yield ['NOTION_UPDATE_PAGE'];
        yield ['SLACK_DELETE_MESSAGE'];
        // An unknown verb is a write: a read wrongly refused is an
        // inconvenience, a write wrongly allowed sends something.
        yield ['GMAIL_TRIAGE_INBOX'];
        // The verb has to lead the action, not sit inside its object.
        yield ['GMAIL_MARK_MESSAGE_AS_READ'];
    }
}
