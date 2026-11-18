<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\KnowledgeIndex;
use Assistant\Application\UnansweredQuestions;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\AccountOrigin;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use User\Domain\ValueObjects\Role;

/**
 * The assistant for the buyers of the market place (lot 7, PR 5): a buyer asks about the courses they bought of a
 * company, never the others of that company; their question left unanswered goes to the company that sells, which
 * counts them and never names them; who bought nothing reaches nothing.
 */
final class BuyerAssistantTest extends AssistantTestCase
{
    private UserEntity $buyer;
    private UserEntity $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = "/api/workspaces/{$this->c->id()}/assistant/questions";
        $this->root = $this->user('root@platform.test');
        $this->root->setRole(Role::ADMIN);
        $this->buyer = $this->buyerNamed('acheteur@exemple.test');
        $this->em()->flush();
    }

    public function testABuyerAsksAboutWhatTheyBoughtOnly(): void
    {
        $bought = $this->onSale('Mettre en forme un texte', self::BOLD);
        $kept = $this->course($this->c, 'Le coffre', 'Le mot de passe du coffre-fort est caché sous le clavier du bureau.');
        $this->paid($this->buyer, $bought);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('Cliquez sur G [1].');

        self::assertSame([], $this->json($this->request('GET', $this->path, $this->buyer))['data']);
        $asked = $this->request('POST', $this->path, $this->buyer, ['question' => 'Comment mettre en gras ? Et le mot de passe du coffre-fort ?', 'course' => $bought['course']]);
        self::assertSame(201, $asked->getStatusCode(), (string) $asked->getBody());
        self::assertSame($bought['course'], $this->json($asked)['data']['sources'][0]['course']);
        $extracts = $this->sentToClaude()[0]['messages'][0]['content'];
        self::assertStringContainsString('bouton G', $extracts);
        self::assertStringNotContainsString('coffre-fort est caché', $extracts, 'never a course of the company they did not buy');

        self::assertSame(404, $this->request('POST', $this->path, $this->buyer, ['question' => 'Le coffre ?', 'course' => $kept])->getStatusCode());
        $stranger = $this->buyerNamed('autre@exemple.test');
        $this->em()->flush();
        foreach (['GET' => [], 'POST' => ['question' => 'Le gras ?']] as $method => $body) {
            self::assertSame(404, $this->request($method, $this->path, $stranger, $body)->getStatusCode(), "$method: who bought nothing");
        }
    }

    public function testTheCompanyThatSellsGetsTheQuestionWithoutTheName(): void
    {
        $bought = $this->onSale('Mettre en forme un texte', self::BOLD);
        $this->paid($this->buyer, $bought);
        $this->service(KnowledgeIndex::class)->run();
        $this->claudeSays('INCONNU');
        $this->request('PUT', "/api/workspaces/{$this->c->id()}/assistant/settings", $this->c->admin, ['show_names' => true]);

        $this->request('POST', $this->path, $this->c->learner, ['question' => 'Comment poser un congé ?']);
        $this->service(UnansweredQuestions::class)->assign();
        $this->groupedAs('1');
        $this->request('POST', $this->path, $this->buyer, ['question' => 'Où demander mes jours de vacances ?']);
        $this->service(UnansweredQuestions::class)->assign();

        $group = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/assistant/unanswered", $this->c->creator))['data']['open'][0];
        self::assertSame([2, 2, ['Test Person'], 1], [$group['count'], $group['people'], $group['names'], $group['buyers']], 'the buyer counted, never named');
        self::assertStringNotContainsString('Diop', (string) json_encode($group));
    }

    private function buyerNamed(string $email): UserEntity
    {
        $buyer = new UserEntity(new Email($email), new FirstName('Awa'), new LastName('Diop'), AccountOrigin::BUYER);
        $buyer->verifyEmail($buyer->getEmailVerificationToken());
        $this->em()->persist($buyer);

        return $buyer;
    }

    private function groupedAs(string $answer): void
    {
        $state = json_decode((string) file_get_contents(self::$stateFile), true) ?: [];
        $state['title'] = $answer;
        file_put_contents(self::$stateFile, json_encode($state));
    }

    /**
     * A course of one text lesson, published and on sale (PurchaseAccessTest).
     *
     * @return array{course: string, listing: string}
     */
    private function onSale(string $title, string $text): array
    {
        $course = $this->course($this->c, $title, $text);
        $path = "/api/workspaces/{$this->c->id()}/courses/$course";
        $this->request('POST', '/admin/api/market/categories', $this->root, ['name' => 'Bureautique']);
        $category = array_column($this->json($this->request('GET', '/admin/api/market/categories', $this->root))['data'], 'id', 'name')['Bureautique'];
        $this->request('PUT', "$path/listing", $this->c->creator, ['price' => 15000, 'category' => $category, 'pitch' => 'Apprendre.']);
        $sent = $this->json($this->request('POST', "$path/listing/submit", $this->c->owner))['data'];
        self::assertSame(200, $this->request('POST', "/admin/api/market/listings/{$sent['id']}/approve", $this->root, [])->getStatusCode());

        return ['course' => $course, 'listing' => $sent['id']];
    }

    /** @param array{course: string, listing: string} $sold */
    private function paid(UserEntity $buyer, array $sold): void
    {
        $id = Uuid::uuid7();
        $db = $this->connection();
        $db->insert('purchase', ['id' => $id->getBytes(), 'user_id' => $buyer->getId()->getValue()->getBytes(), 'reference' => 'buy-' . $id, 'status' => 'paid', 'total' => 15000, 'fees' => 525, 'paid_at' => time(), 'created_at' => time()], ['id' => ParameterType::BINARY, 'user_id' => ParameterType::BINARY]);
        $db->insert('purchase_item', ['id' => Uuid::uuid7()->getBytes(), 'purchase_id' => $id->getBytes(), 'workspace_id' => $this->c->workspace->getId()->getValue()->getBytes(), 'course_id' => Uuid::fromString($sold['course'])->getBytes(), 'listing_id' => Uuid::fromString($sold['listing'])->getBytes(), 'title' => 'Mettre en forme', 'price' => 15000, 'commission' => 3000, 'fee_share' => 525, 'created_at' => time()], ['id' => ParameterType::BINARY, 'purchase_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'course_id' => ParameterType::BINARY, 'listing_id' => ParameterType::BINARY]);
    }
}
