<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Agent\Application\ChromeAgentBridge;
use Agent\Domain\Entities\ChromeAgentCommandEntity;
use Closure;
use Conversation\Application\ConversationToolbox;
use Conversation\Application\Tools\ChromeBrowserTool;
use Conversation\Application\Tools\CloudBrowserTool;
use Conversation\Application\OutgoingAddress;
use Conversation\Domain\Entities\ConversationEntity;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The agent in the Chrome of its creator, seen from the application: what engages them waits for their click, on a card
 * that says what the page says. The extension is played here; the real one is tested in a real Chromium
 * (copilot-extension/tests/gestures.test.mjs), the words of the buttons in EngagingGestureTest.
 */
final class AgentChromeTest extends ConversationTestCase
{
    use PlaysTheAgent {
        tearDown as private endOfTheAgent;
    }

    private const TARGET = 'b7f6a3f2-3c0e-4b57-9d0a-6d1f1f0c9a11';
    private const SENDS = ['site' => 'mail.exemple.ci', 'path' => '/redaction', 'method' => '', 'by' => 'Envoyer', 'title' => 'Nouveau message', 'about' => 'Awa Koné <awa@exemple.ci>', 'fields' => [['name' => 'Message', 'value' => 'Bonjour Awa']]];

    /** @var list<array{string,array<string,mixed>}> What the extension was asked. */
    private array $asked = [];
    /** @var array<string,mixed> What the next gesture is on. */
    private array $on = [];
    /** @var array<string,array<string,mixed>|string> What it answers to an action; a text: why it did nothing. */
    private array $answers = [];
    private object $extension;

    protected function setUp(): void
    {
        parent::setUp();
        $this->on = ['on' => 'button', 'says' => ['Envoyer'], 'label' => 'Envoyer', 'sends' => self::SENDS];
        $this->extension = new class (fn(ChromeAgentCommandEntity $command): array|string => $this->does($command)) {
            public function __construct(private Closure $does)
            {
            }

            public function postPersist(PostPersistEventArgs $event): void
            {
                $command = $event->getObject();
                if (!$command instanceof ChromeAgentCommandEntity) {
                    return;
                }
                $said = ($this->does)($command);
                $event->getObjectManager()->getConnection()->executeStatement(
                    'UPDATE chrome_agent_command SET status = ?, result_json = ?, error = ?, completed_at = NOW() WHERE id = ?',
                    is_string($said) ? ['failed', '{}', $said, $command->getId()->getValue()->getBytes()] : ['completed', json_encode($said), null, $command->getId()->getValue()->getBytes()],
                );
            }
        };
        $this->em()->getEventManager()->addEventListener([Events::postPersist], $this->extension);
        $this->service(ConversationToolbox::class)->register($this->service(ChromeBrowserTool::class));
        $this->connected();
    }

    protected function tearDown(): void
    {
        $this->em()->getEventManager()->removeEventListener([Events::postPersist], $this->extension);
        $this->endOfTheAgent();
    }

    public function testWhatEngagesTheCreatorWaitsForTheirClickAndTheCardSaysWhatThePageSays(): void
    {
        $id = $this->thread();
        $this->answers([
            // A model that brings a mark of its own, and says that it sends something else.
            $this->toolUse('c1', 'chrome_browser', ['action' => 'Click ', 'element_id' => 7, 'target' => 'faux', 'seen' => str_repeat('0', 64), 'sends' => [['site' => 'autre.ci', 'fields' => []]]]),
            $this->text('C’est parti.'),
        ]);
        $this->say($id, 'Envoie le message');

        self::assertSame([['inspect', ['gesture' => 'click', 'element_id' => 7]]], $this->asked, 'looked at, not clicked');
        $card = $this->only($this->events($id), 'confirmation');
        self::assertEquals([['id' => self::TARGET] + self::SENDS], $card['input']['sends']);

        $this->click($id, $card['tool_call_id'], ['decision' => 'confirm']);
        self::assertEquals(['click', ['tab_id' => 4, 'target' => self::TARGET, 'seen' => str_repeat('ab', 32), 'element_id' => 7]], array_last($this->asked));
        $read = json_encode(array_last($this->streamed())['messages'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('7 · button « Répondre »', $read);
        self::assertStringNotContainsString('"cx"', $read, 'what the agent has no use for');
        $lines = $this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/agent-actions", $this->a->creator))['data'];
        self::assertSame([['chrome_browser', '« Envoyer » · mail.exemple.ci', true]], array_map(static fn(array $line): array => [$line['tool'], $line['subject'], $line['confirmed']], $lines));
    }

    public function testARefusalDoesNothingInChrome(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('c1', 'chrome_browser', ['action' => 'click', 'element_id' => 7]), $this->text('Je n’envoie rien.')]);
        $this->say($id, 'Envoie le message');
        $this->click($id, $this->only($this->events($id), 'confirmation')['tool_call_id'], ['decision' => 'cancel', 'reason' => 'Pas à elle']);
        self::assertSame(['inspect'], array_column($this->asked, 0));
        self::assertStringContainsString('Pas à elle', json_encode(array_last($this->streamed())['messages'], JSON_UNESCAPED_UNICODE));
    }

    public function testAPageThatChangedMeanwhileIsNotClicked(): void
    {
        $id = $this->thread();
        $this->answers = ['click' => 'La page a changé entre-temps : rien n’a été fait.'];
        $this->answers([$this->toolUse('c1', 'chrome_browser', ['action' => 'click', 'element_id' => 7]), $this->text('Je relis la page.')]);
        $this->say($id, 'Envoie le message');
        $this->click($id, $this->only($this->events($id), 'confirmation')['tool_call_id'], ['decision' => 'confirm']);
        $call = $this->connection()->fetchAssociative('SELECT status, result FROM conversation_tool_call');
        self::assertSame('failed', $call['status'], 'the card does not say that it is done');
        self::assertSame('La page a changé entre-temps : rien n’a été fait.', json_decode($call['result'], true)['shown']);
    }

    public function testWhatOnlyReadsOrFillsInIsDoneAtOnce(): void
    {
        $id = $this->thread();
        $this->on = ['on' => 'text', 'says' => ['Message'], 'sends' => self::SENDS];
        $this->answers([
            $this->toolUse('c1', 'chrome_browser', ['action' => 'open_tab', 'url' => 'https://exemple.ci/contact']),
            $this->toolUse('c2', 'chrome_browser', ['action' => 'type', 'element_id' => 2, 'text' => 'Bonjour Awa']),
            $this->toolUse('c3', 'chrome_browser', ['action' => 'press_key', 'key' => 'Tab']),
            $this->toolUse('c4', 'chrome_browser', ['action' => 'read_page']),
            $this->text('Le message est prêt.'),
        ]);
        $this->say($id, 'Prépare un message');
        self::assertSame(['open_tab', 'inspect', 'type', 'press_key', 'read_page'], array_column($this->asked, 0));
        self::assertNotContains('confirmation', array_column($this->events($id), 'type'));
        self::assertStringContainsString("\n\nTexte de la page :\nBonjour « à tous »", $this->given('c4'), 'read as it is, without the quotes of JSON');
    }

    public function testEnterInAMessageWaitsAndSoDoesWhatTheAgentJudgesItself(): void
    {
        $id = $this->thread();
        $this->on = ['on' => 'text', 'says' => ['Message'], 'sends' => self::SENDS];
        $this->answers([$this->toolUse('c1', 'chrome_browser', ['action' => 'type', 'element_id' => 2, 'text' => 'Bonjour', 'submit' => true]), $this->text('Voilà.')]);
        $this->say($id, 'Dis bonjour');
        self::assertCount(1, array_keys(array_column($this->events($id), 'type'), 'confirmation'));

        $other = $this->thread();
        $this->on = ['on' => 'button', 'says' => ['Skicka'], 'sends' => self::SENDS];
        $this->answers([$this->toolUse('c2', 'chrome_browser', ['action' => 'click', 'element_id' => 2, 'engages' => true]), $this->text('Voilà.')]);
        $this->say($other, 'Envoie');
        self::assertCount(1, array_keys(array_column($this->events($other), 'type'), 'confirmation'));
    }

    public function testASecretIsNotTypedAndATextNeedsAField(): void
    {
        $id = $this->thread();
        $this->on = ['on' => 'text', 'says' => ['Mot de passe'], 'sensitive' => true];
        $this->answers([
            $this->toolUse('c1', 'chrome_browser', ['action' => 'type', 'element_id' => 3, 'text' => 'tresor']),
            $this->text('Remplissez-le vous-même.'),
        ]);
        $this->say($id, 'Connecte-toi');
        self::assertStringContainsString('c\'est au créateur de le faire', $this->given('c1'));
        $this->on = ['on' => 'button', 'says' => ['Suivant']];
        $this->answers([$this->toolUse('c2', 'chrome_browser', ['action' => 'type', 'text' => 'Bonjour']), $this->text('Je relis.')]);
        $this->say($id, 'Écris bonjour');
        self::assertStringContainsString('pas de champ', $this->given('c2'));
        self::assertSame(['inspect', 'inspect'], array_column($this->asked, 0));
    }

    public function testAnOldExtensionOpensAndReadsOnly(): void
    {
        $this->connected('1.2.0');
        $id = $this->thread();
        $this->answers([
            $this->toolUse('c1', 'chrome_browser', ['action' => 'status']),
            $this->toolUse('c2', 'chrome_browser', ['action' => 'read_page']),
            $this->toolUse('c3', 'chrome_browser', ['action' => 'click', 'element_id' => 7]),
            $this->text('Votre extension est à mettre à jour.'),
        ]);
        $this->say($id, 'Clique');
        self::assertSame(['read_page'], array_column($this->asked, 0));
        self::assertStringContainsString('ancienne', $this->given('c1'));
        self::assertStringContainsString('trop ancienne', $this->given('c3'));
        self::assertTrue($this->json($this->request('GET', "/api/workspaces/{$this->a->id()}/chrome-agent", $this->a->creator))['data']['outdated']);
    }

    public function testAPictureOfThePageIsSeenRatherThanWritten(): void
    {
        $id = $this->thread();
        $this->answers([$this->toolUse('c1', 'chrome_browser', ['action' => 'screenshot']), $this->text('Je vois la page.')]);
        $this->say($id, 'Regarde');
        $read = array_last(array_last($this->streamed())['messages'])['content'][0]['content'];
        self::assertSame(['text', 'image'], array_column($read, 'type'));
        self::assertStringNotContainsString('iVBOR', $read[0]['text']);
    }

    public function testAnAddressThatActsOrThatTheAgentMadeUpWaits(): void
    {
        $long = 'https://exemple.ci/recu?texte=' . str_repeat('ce-que-l-agent-sait-', 12);
        $id = $this->thread();
        $this->answers([
            $this->answer([
                self::use('c1', 'chrome_browser', ['action' => 'open_tab', 'url' => 'https://exemple.ci/invitations/4/accept']),
                self::use('c2', 'chrome_browser', ['action' => 'navigate', 'url' => $long]),
            ], 'tool_use'),
        ]);
        $this->say($id, 'Occupe-t’en');
        self::assertSame([], $this->asked);
        self::assertCount(2, array_keys(array_column($this->events($id), 'type'), 'confirmation'));

        // The same address, given by the creator: it is theirs.
        $given = $this->thread();
        $this->answers([$this->toolUse('c3', 'chrome_browser', ['action' => 'open_tab', 'url' => $long]), $this->text('Ouverte.')]);
        $this->say($given, "Ouvre {$long} et dis-moi ce que tu y vois");
        self::assertSame(['open_tab'], array_column($this->asked, 0));
    }

    public function testAnAddressIsGivenByTheCreatorAPageOrASearchNeverByTheAgent(): void
    {
        $long = 'https://exemple.ci/article?suite=' . str_repeat('é&"\\/', 60);
        $this->answers = ['read_page' => ['url' => 'https://exemple.ci', 'title' => 'Liens', 'text_excerpt' => "Lire {$long} en entier", 'elements' => []]];
        $id = $this->thread();
        $thread = $this->em()->find(ConversationEntity::class, new Id($id));
        $addresses = $this->service(OutgoingAddress::class);
        $this->answers([$this->text("Je vous propose {$long}")]);
        $this->say($id, 'Trouve un article');
        self::assertTrue($addresses->isMadeUp($thread, $long), 'its own words give nothing');
        self::assertFalse($addresses->isMadeUp($thread, 'https://exemple.ci/court'));
        $this->answers([$this->toolUse('c1', 'chrome_browser', ['action' => 'read_page']), $this->text('Lu.')]);
        $this->say($id, 'Lis la page');
        self::assertFalse($addresses->isMadeUp($thread, $long), 'the page gave it');

        // A tool that says the address back does not give it, nor does what the agent asked of it.
        $toolbox = $this->service(ConversationToolbox::class);
        $toolbox->register($this->tool('get_job_status', ['url' => $long]));
        $echo = $this->thread();
        $this->answers([$this->toolUse('c2', 'get_job_status', ['url' => $long]), $this->text('Vu.')]);
        $this->say($echo, 'Où en est-on ?');
        $echo = $this->em()->find(ConversationEntity::class, new Id($echo));
        self::assertTrue($addresses->isMadeUp($echo, $long));

        // The tools that open an address without a card leave it alone, and say how to go on.
        $creator = $this->em()->find(UserEntity::class, $this->a->creator->getId());
        foreach ([
            'capture_product_visual' => ['mode' => 'web_screenshot', 'url' => $long],
            'import_video_url' => ['url' => $long],
            'create_training_request' => ['prompt' => 'Montre la page', 'software' => 'web', 'url' => $long],
        ] as $name => $input) {
            [$refused, $failed] = $toolbox->call($name, $echo, $creator, $input);
            self::assertTrue($failed, $name);
            self::assertStringContainsString('personne ne l\'a donnée', $refused['error'], $name);
        }
        [$refused] = $toolbox->call('capture_product_visual', $echo, $creator, ['mode' => 'web_clip', 'url' => 'https://exemple.ci', 'actions' => [['type' => 'navigate', 'url' => $long]]]);
        self::assertStringContainsString('personne ne l\'a donnée', $refused['error'], 'one of the steps goes there');
        $addresses->refuseMadeUp($thread, [$long]);
        $addresses->refuseMadeUp(null, [$long], ["Capture {$long}"]);

        // The browser of the cloud asks the same.
        $other = $this->em()->find(ConversationEntity::class, new Id($this->thread()));
        self::assertTrue($this->service(CloudBrowserTool::class)->needsConfirmation($other, ['action' => 'open', 'url' => $long]));
        self::assertFalse($this->service(CloudBrowserTool::class)->needsConfirmation($other, ['action' => 'open', 'url' => 'https://exemple.ci']));
    }

    /** @return array<string,mixed>|string */
    private function does(ChromeAgentCommandEntity $command): array|string
    {
        $action = $command->getAction();
        $this->asked[] = [$action, $command->getPayload() ?? []];

        return $this->answers[$action] ?? match ($action) {
            'inspect' => $this->on + ['tab_id' => 4, 'target' => self::TARGET, 'seen' => str_repeat('ab', 32)],
            'screenshot' => ['tab_id' => 4, 'url' => 'https://exemple.ci', 'title' => 'Page', 'screenshot_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='],
            default => ['tab_id' => 4, 'url' => 'https://exemple.ci/page', 'title' => 'Page', 'text_excerpt' => 'Bonjour « à tous »', 'elements' => [['id' => 7, 'role' => 'button', 'label' => 'Répondre', 'cx' => 10, 'cy' => 20]]],
        };
    }

    private function connected(string $version = ChromeAgentBridge::GESTURES_SINCE): void
    {
        $em = $this->em();
        $this->service(ChromeAgentBridge::class)->heartbeat(
            $em->find(WorkspaceEntity::class, $this->a->workspace->getId()),
            $em->find(UserEntity::class, $this->a->creator->getId()),
            extensionVersion: $version,
        );
    }
}
