<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Application\ChromeAgentBridge;
use Agent\Application\CloudBrowserSessions;
use Agent\Domain\Entities\CloudBrowserSessionEntity;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Workspace\Domain\Entities\WorkspaceEntity;

final class ChromeAgentBridgeTest extends TestCase
{
    public function testValidateTargetUrlAllowsHttpAndHttpsAndRejectsDangerousSchemes(): void
    {
        self::assertSame('https://claude.ai/new', ChromeAgentBridge::validateTargetUrl('https://claude.ai/new'));
        self::assertSame('http://localhost:3000/dashboard', ChromeAgentBridge::validateTargetUrl('http://localhost:3000/dashboard'));

        foreach ([
            '',
            'chrome://settings',
            'edge://flags',
            'file:///etc/passwd',
            'javascript:alert(1)',
            'data:text/html,<h1>x</h1>',
            'about:blank',
            'ftp://files.example.com/a',
        ] as $bad) {
            try {
                ChromeAgentBridge::validateTargetUrl($bad);
                self::fail("Expected InvalidArgumentException for {$bad}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testSanitizeTabsStripsSecretsAndBoundsFields(): void
    {
        $tabs = ChromeAgentBridge::sanitizeTabs([
            [
                'tab_id' => 101,
                'title' => '  Portia Chat  ',
                'url' => 'https://recette.avatawork.com/app/chat/abc?tab=1&token=SECRET&access_token=NOPE',
                'active' => true,
                'group_id' => 42,
            ],
            [
                'tab_id' => 102,
                'title' => 'Claude',
                'url' => 'https://claude.ai/new',
                'active' => false,
                'group_id' => 42,
            ],
            [
                'tab_id' => 0,
                'title' => 'Invalid zero id',
                'url' => 'https://example.com',
            ],
            [
                'tab_id' => 103,
                'title' => 'Internal Chrome',
                'url' => 'chrome://extensions',
                'active' => false,
            ],
        ]);

        self::assertCount(3, $tabs);
        self::assertSame(101, $tabs[0]['tab_id']);
        self::assertSame('Portia Chat', $tabs[0]['title']);
        self::assertSame('https://recette.avatawork.com/app/chat/abc?tab=1', $tabs[0]['url']);
        self::assertSame('recette.avatawork.com', $tabs[0]['host']);
        self::assertTrue($tabs[0]['active']);
        self::assertSame(42, $tabs[0]['group_id']);

        self::assertSame(102, $tabs[1]['tab_id']);
        self::assertSame('claude.ai', $tabs[1]['host']);

        // Non-http(s) tab URLs are scrubbed cleanly
        self::assertSame('', $tabs[2]['url']);
    }

    public function testValidateActionAcceptsGroupedTabWorkflowAndRejectsUnsafeInputs(): void
    {
        $open = ChromeAgentBridge::validateAction('open_tab', ['url' => 'https://claude.ai']);
        self::assertSame('https://claude.ai', $open['url']);
        self::assertTrue($open['active']);

        $switch = ChromeAgentBridge::validateAction('switch_tab', ['tab_id' => 12]);
        self::assertSame(12, $switch['tab_id']);

        $seen = ['target' => 'b7f6a3f2-3c0e-4b57-9d0a-6d1f1f0c9a11', 'seen' => str_repeat('ab', 32)];
        $click = ChromeAgentBridge::validateAction('click', ['tab_id' => 12, 'element_id' => 5] + $seen);
        self::assertSame(['tab_id' => 12] + $seen + ['element_id' => 5], $click);

        $type = ChromeAgentBridge::validateAction('type', ['text' => 'Bonjour', 'submit' => true] + $seen);
        self::assertSame('Bonjour', $type['text']);
        self::assertTrue($type['submit']);
        self::assertTrue($type['clear']);

        $key = ChromeAgentBridge::validateAction('press_key', ['key' => 'Enter'] + $seen);
        self::assertSame('Enter', $key['key']);
        self::assertSame('Space', ChromeAgentBridge::validateAction('press_key', ['key' => ' '] + $seen)['key'], 'a space was taken for Enter');
        self::assertSame(['key' => 'Tab'], ChromeAgentBridge::validateAction('press_key', ['key' => 'Tab']), 'a key that only moves is not looked at');

        $scroll = ChromeAgentBridge::validateAction('scroll', ['delta_y' => 99999]);
        self::assertSame(3000, $scroll['delta_y']);

        // Reject unknown action
        try {
            ChromeAgentBridge::validateAction('eval_js', ['code' => 'alert(1)']);
            self::fail('Expected unknown action rejection');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Reject click without target
        try {
            ChromeAgentBridge::validateAction('click', ['tab_id' => 12]);
            self::fail('Expected missing click target rejection');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // Reject unsafe key
        try {
            ChromeAgentBridge::validateAction('press_key', ['key' => 'F12'] + $seen);
            self::fail('Expected unsafe key rejection');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @dataProvider unseen
     * @param array<string,mixed> $payload
     */
    public function testAGestureThatNobodyLookedAtIsRefused(string $action, array $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('inspect');
        ChromeAgentBridge::validateAction($action, $payload);
    }

    /** @return iterable<array{string,array<string,mixed>}> */
    public static function unseen(): iterable
    {
        yield ['click', ['element_id' => 5]];
        yield ['type', ['text' => 'Bonjour']];
        yield ['press_key', ['key' => 'Enter']];
        yield ['press_key', []];
        yield ['click', ['element_id' => 5, 'target' => 'n’importe quoi', 'seen' => str_repeat('0', 64)]];
        yield ['click', ['element_id' => 5, 'target' => 'b7f6a3f2-3c0e-4b57-9d0a-6d1f1f0c9a11', 'seen' => 'court']];
    }

    public function testALookIsTheGestureWithoutItsMark(): void
    {
        self::assertSame(['gesture' => 'type', 'tab_id' => 3, 'text' => 'Bonjour', 'clear' => true, 'submit' => false], ChromeAgentBridge::validateAction('inspect', ['gesture' => 'type', 'tab_id' => 3, 'text' => 'Bonjour']));
        $this->expectException(InvalidArgumentException::class);
        ChromeAgentBridge::validateAction('inspect', ['gesture' => 'open_tab', 'url' => 'https://exemple.ci']);
    }

    public function testALongTextIsRefusedRatherThanCut(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ChromeAgentBridge::validateAction('inspect', ['gesture' => 'type', 'text' => str_repeat('a', 8001)]);
    }

    public function testCloudBrowserSessionViewOnlyExposesLiveStreamUrlsWhenExplicitlyRequested(): void
    {
        $ws = $this->createStub(WorkspaceEntity::class);
        $session = new CloudBrowserSessionEntity($ws, null, 'example.com', 'https://example.com', 'Test');
        $session->attachLiveSession('11111111-2222-3333-4444-555555555555', 'secret_stream_tok_abc');

        $publicView = CloudBrowserSessions::view($session);
        self::assertTrue($publicView['is_live']);
        self::assertArrayNotHasKey('stream_url', $publicView);
        self::assertArrayNotHasKey('events_url', $publicView);
        self::assertArrayNotHasKey('frame_url', $publicView);

        $ownerView = CloudBrowserSessions::view($session, true);
        self::assertSame(
            '/live-browser/stream/11111111-2222-3333-4444-555555555555?t=secret_stream_tok_abc',
            $ownerView['stream_url'],
        );
        self::assertSame(
            '/live-browser/events/11111111-2222-3333-4444-555555555555?t=secret_stream_tok_abc',
            $ownerView['events_url'],
        );
        self::assertSame(
            '/live-browser/frame/11111111-2222-3333-4444-555555555555?t=secret_stream_tok_abc',
            $ownerView['frame_url'],
        );
    }
}
