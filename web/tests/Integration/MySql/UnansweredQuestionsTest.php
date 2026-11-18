<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\KnowledgeIndex;
use Conversation\Application\Tools\LearnerQuestionsTool;
use Conversation\Domain\Entities\ConversationEntity;
use Shared\Domain\ValueObjects\Id;

/**
 * The questions left unanswered (lot 7, PR 3): those alike gathered for who builds the courses, never who asked
 * unless the company chooses it; a tutorial asked, a group set aside or opened again, in this company only; the
 * conversation of the creator lists them, never with names.
 */
final class UnansweredQuestionsTest extends AssistantTestCase
{
    private string $unanswered;

    protected function setUp(): void
    {
        parent::setUp();
        $this->unanswered = "/api/workspaces/{$this->c->id()}/assistant/unanswered";
        $this->course($this->c, 'Mettre en forme un texte', self::BOLD);
        $this->service(KnowledgeIndex::class)->run();
    }

    public function testTheCreatorsSeeThemGatheredWithoutNames(): void
    {
        $this->claudeSays('INCONNU');
        $this->ask($this->c->learner, 'Comment poser un congé ?');
        $this->ask($this->c->creator, 'Comment exporter la paie du mois ?');
        $this->ask($this->c->learner, 'Comment poser un congé payé ?');
        $this->claudeSays('Cliquez sur G [1].');
        $this->ask($this->c->learner, 'Comment mettre en gras ?');

        $lists = $this->json($this->request('GET', $this->unanswered, $this->c->creator));
        self::assertFalse($lists['show_names']);
        $open = $lists['data']['open'];
        self::assertSame(['Comment poser un congé payé ?', 'Comment exporter la paie du mois ?'], array_column($open, 'question'), 'the latest first, those alike together, the answered one out');
        self::assertSame([['Comment poser un congé ?'], 2, 1, null], [$open[0]['phrasings'], $open[0]['count'], $open[0]['people'], $open[0]['names']]);
        self::assertSame([], $lists['data']['requested']);

        // Their meaning kept, the answered ones without.
        self::assertEquals([0, 3], $this->connection()->fetchFirstColumn("SELECT COUNT(embedding) FROM learner_question WHERE status = 'answered' UNION ALL SELECT COUNT(embedding) FROM learner_question WHERE status = 'unanswered'"));

        self::assertSame(403, $this->request('GET', $this->unanswered, $this->c->learner)->getStatusCode(), 'a learner does not see them');
        $other = $this->company('autre');
        self::assertContains($this->request('GET', $this->unanswered, $other->owner)->getStatusCode(), [403, 404]);
        self::assertSame(['open' => [], 'requested' => []], $this->json($this->request('GET', "/api/workspaces/{$other->id()}/assistant/unanswered", $other->owner))['data']);
    }

    public function testTheCompanyChoosesToShowWhoAsked(): void
    {
        $this->claudeSays('INCONNU');
        $this->ask($this->c->learner, 'Comment poser un congé ?');
        $settings = "/api/workspaces/{$this->c->id()}/assistant/settings";

        self::assertSame(403, $this->request('PUT', $settings, $this->c->creator, ['show_names' => true])->getStatusCode(), 'who manages the company decides');
        self::assertSame(422, $this->request('PUT', $settings, $this->c->admin, ['show_names' => 'oui'])->getStatusCode());
        self::assertSame(['show_names' => true], $this->json($this->request('PUT', $settings, $this->c->admin, ['show_names' => true]))['data']);
        self::assertTrue($this->json($this->request('GET', "/api/workspaces/{$this->c->id()}", $this->c->owner))['assistant_show_names']);
        self::assertSame(['Test Person'], $this->json($this->request('GET', $this->unanswered, $this->c->creator))['data']['open'][0]['names']);
        self::assertNotSame([], $this->audited('workspace.assistant.updated'));
    }

    public function testATutorialAskedSetAsideOrOpenedAgainInThisCompanyOnly(): void
    {
        $this->claudeSays('INCONNU');
        $this->ask($this->c->learner, 'Comment poser un congé ?');
        $this->ask($this->c->learner, 'Comment exporter la paie du mois ?');
        $other = $this->company('autre');
        $this->ask($other->learner, 'Comment poser un congé ?', $other);
        [$payroll, $leave] = $this->json($this->request('GET', $this->unanswered, $this->c->creator))['data']['open'];
        $theirs = $this->json($this->request('GET', "/api/workspaces/{$other->id()}/assistant/unanswered", $other->owner))['data']['open'][0]['ids'];

        foreach (['none' => [], 'not a list' => 'x', 'not an id' => ['nope']] as $case => $ids) {
            self::assertSame(422, $this->request('POST', "$this->unanswered/request", $this->c->creator, ['ids' => $ids])->getStatusCode(), $case);
        }
        $lists = $this->json($this->request('POST', "$this->unanswered/request", $this->c->creator, ['ids' => [...$leave['ids'], ...$theirs]]))['data'];
        self::assertSame([[$payroll['question']], [$leave['question']]], [array_column($lists['open'], 'question'), array_column($lists['requested'], 'question')]);
        self::assertCount(1, $this->json($this->request('GET', "/api/workspaces/{$other->id()}/assistant/unanswered", $other->owner))['data']['open'], 'theirs untouched');

        $lists = $this->json($this->request('POST', "$this->unanswered/dismiss", $this->c->creator, ['ids' => $payroll['ids']]))['data'];
        self::assertSame([], $lists['open'], 'set aside: out of sight');
        $lists = $this->json($this->request('POST', "$this->unanswered/reopen", $this->c->creator, ['ids' => [...$leave['ids'], ...$payroll['ids']]]))['data'];
        self::assertCount(2, $lists['open']);
        self::assertSame([], $lists['requested']);
    }

    public function testTheConversationListsThemWithoutNames(): void
    {
        $this->claudeSays('INCONNU');
        $this->ask($this->c->learner, 'Comment poser un congé ?');
        $this->request('PUT', "/api/workspaces/{$this->c->id()}/assistant/settings", $this->c->admin, ['show_names' => true]);
        $thread = $this->json($this->request('POST', "/api/workspaces/{$this->c->id()}/conversations", $this->c->creator, []))['id'];
        $conversation = $this->em()->find(ConversationEntity::class, new Id($thread));
        self::assertInstanceOf(ConversationEntity::class, $conversation);

        $listed = $this->service(LearnerQuestionsTool::class)->call($conversation, $this->c->creator, []);
        self::assertSame(1, $listed['count']);
        self::assertSame('Comment poser un congé ?', $listed['groups'][0]['question']);
        self::assertArrayNotHasKey('names', $listed['groups'][0]);
        self::assertStringNotContainsString('Test Person', (string) json_encode($listed));
        self::assertSame('/app/inspiration?tab=asked', $listed['url']);
    }

    private function ask(\User\Domain\Entities\UserEntity $user, string $question, ?Company $company = null): void
    {
        $company ??= $this->c;
        $asked = $this->request('POST', "/api/workspaces/{$company->id()}/assistant/questions", $user, ['question' => $question]);
        self::assertSame(201, $asked->getStatusCode(), (string) $asked->getBody());
    }
}
