<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Application\AiModels;
use Ai\Infrastructure\OpenRouterCatalog;
use Billing\Application\Services\CreditRates;
use ReflectionProperty;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * Costs and credits (crédit unifié, PR 2): Aikeedo's calculator, the lines and where their cost comes from, a margin
 * or a cost of the founder's, a frozen price that no cost moves, the journal, and the screen for the super-admin only.
 */
final class CreditRatesTest extends HttpTestCase
{
    private UserEntity $admin;
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->user('root@platform.test');
        $this->admin->setRole(Role::ADMIN);
        $this->em()->flush();

        // A catalog of OpenRouter written here: nothing is fetched.
        $dir = (new ReflectionProperty(OpenRouterCatalog::class, 'cacheDir'))->getValue($this->service(OpenRouterCatalog::class));
        $this->file = rtrim($dir, '/') . '/openrouter/catalog.json';
        @mkdir(dirname($this->file), 0775, true);
        $raw = [['id' => 'openai/gpt-test', 'name' => 'OpenAI: GPT Test', 'context_length' => 1000,
            'architecture' => ['input_modalities' => ['text'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.0000025', 'completion' => '0.00001'], 'supported_parameters' => ['tools'], 'endpoints' => []]];
        $models = array_map(static fn(array $m): array => OpenRouterCatalog::facts($m, false), $raw);
        file_put_contents($this->file, json_encode(['models' => $models, 'fetched_at' => time()]));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function testTheCalculatorIsAikeedos(): void
    {
        self::assertEqualsWithDelta(1.25, CreditRates::priced(1.0, 20), 1e-9, '20 %: 1 + 0.2 / 0.8');
        self::assertEqualsWithDelta(2.0, CreditRates::priced(1.0, 50), 1e-9);
        self::assertEqualsWithDelta(2.0, CreditRates::priced(1.0, 100), 1e-9, 'from 100 %: 1 + m');
        self::assertEqualsWithDelta(3.0, CreditRates::priced(1.0, 200), 1e-9);
        self::assertEqualsWithDelta(1.0, CreditRates::priced(1.0, 0), 1e-9);
    }

    public function testEveryLineHasItsCostItsSourceAndItsCredits(): void
    {
        $rates = $this->rates();
        $this->service(AiModels::class)->addFromCatalog('openai/gpt-test');
        $lines = array_column($rates->lines(), null, 'key');

        $sonnet = $lines['anthropic/claude-sonnet-5-5:input'];
        self::assertSame(['grid', 2.0, 1_000_000], [$sonnet['source'], $sonnet['cost_usd'], $sonnet['unit_size']]);
        self::assertEqualsWithDelta(2.0 * 1.25 * 1000, $sonnet['credits'], 1e-6, 'per million tokens, at 20 % and 1000 credits a dollar');

        $openRouter = $lines['openrouter/openai/gpt-test:output'];
        self::assertSame('openrouter', $openRouter['source']);
        self::assertEqualsWithDelta(10.0, $openRouter['cost_usd'], 1e-9, 'the catalog price per token, per million');
        self::assertEqualsWithDelta(2.5, $lines['openrouter/openai/gpt-test:cache_read']['cost_usd'], 1e-9, 'no price said for its cache: that of the input');

        self::assertSame(['grid', 0.24], [$lines['elevenlabs:characters']['source'], $lines['elevenlabs:characters']['cost_usd']]);
        self::assertSame('setting', $lines['composio:call']['source']);
        self::assertEqualsWithDelta(0.5 * 2.0 * 1.25, $rates->creditsFor('anthropic/claude-sonnet-5-5:input', 500_000) / 1000, 1e-9);
        self::assertEqualsWithDelta(0.24 * 1.25 * 1000, $rates->creditsFor('elevenlabs:characters', 1000), 1e-6);
    }

    public function testAMarginOrACostOfTheFoundersWinsAndIsJournaled(): void
    {
        $rates = $this->rates();
        $rates->change('anthropic/claude-haiku-5-5:output', ['margin' => 50.0], (string) $this->admin->getId()->getValue());
        $rates->change('elevenlabs:characters', ['cost_usd' => 0.3], null);
        $lines = array_column($rates->lines(), null, 'key');

        self::assertEqualsWithDelta(0.5 * 2 * 1000, $lines['anthropic/claude-haiku-5-5:output']['credits'], 1e-6);
        self::assertSame('manual', $lines['elevenlabs:characters']['source']);
        self::assertEqualsWithDelta(0.3 * 1.25 * 1000, $lines['elevenlabs:characters']['credits'], 1e-6);

        $rates->change('elevenlabs:characters', ['cost_usd' => null], null);
        self::assertSame('grid', array_column($rates->lines(), null, 'key')['elevenlabs:characters']['source'], 'back to automatic');

        $journal = $rates->journalEntries();
        self::assertSame(['elevenlabs:characters', 'cost_usd', '0.3', null], [$journal[0]['line_key'], $journal[0]['field'], $journal[0]['before_value'], $journal[0]['after_value']]);
        self::assertSame(['margin', null, '50'], [$journal[2]['field'], $journal[2]['before_value'], $journal[2]['after_value']]);
    }

    public function testAFrozenPriceStaysWhateverTheCostBecomes(): void
    {
        $rates = $this->rates();
        $rates->change('storage:gb_month', ['frozen' => true], null);
        $rates->change('storage:gb_month', ['cost_usd' => 1.0, 'margin' => 90.0], null);
        $line = array_column($rates->lines(), null, 'key')['storage:gb_month'];
        self::assertTrue($line['frozen']);
        self::assertEqualsWithDelta(0.015 * 1.25 * 1000, $line['credits'], 1e-6, 'the credits of when it was frozen');
        self::assertEqualsWithDelta(1.0 * 10 * 1000, $line['computed_credits'], 1e-6, 'what the calculator would give now');

        $rates->change('storage:gb_month', ['frozen' => false], null);
        self::assertEqualsWithDelta(10_000.0, array_column($rates->lines(), null, 'key')['storage:gb_month']['credits'], 1e-6);

        // Every line of the grid has a cost since #326: a line has no price while credits per dollar are not set.
        $unpriced = new CreditRates($this->em(), $this->service(AiModels::class), $this->service(OpenRouterCatalog::class), null, 20, 600);
        self::assertNull(array_column($unpriced->lines(), null, 'key')['email:message']['credits']);
        $this->expectException(\InvalidArgumentException::class);
        $unpriced->change('email:message', ['frozen' => true], null);
    }

    public function testEachSeatHasItsMaxCredits(): void
    {
        $this->company('seats');
        $plan = $this->em()->getRepository(\Billing\Domain\Entities\PlanEntity::class)->findAll()[0];
        $plan->setLearnerSeatPrice(600);
        $this->em()->flush();

        $row = array_column($this->rates()->plans(), null, 'title')[$plan->getTitle()->value];
        self::assertEqualsWithDelta(5000 / 600 * 1000, $row['max_credits'], 1e-6, 'the Creator seat: its price at 600 francs and 1000 credits a dollar');
        self::assertSame(600, $row['learner_price']);
        self::assertEqualsWithDelta(1000.0, $row['learner_max_credits'], 1e-6, 'the Learner seat: 600 francs, a dollar, 1000 credits');
    }

    public function testTheScreenIsTheSuperAdminsAndJournalsTheSettings(): void
    {
        $answer = $this->request('GET', '/admin/api/credit-rates', $this->admin);
        self::assertSame(200, $answer->getStatusCode(), (string) $answer->getBody());
        $screen = $this->json($answer);
        self::assertNotEmpty($screen['lines']);
        self::assertArrayHasKey('max_credits', $screen['plans'][0] ?? ['max_credits' => null]);
        self::assertArrayHasKey('learner_max_credits', $screen['plans'][0] ?? ['learner_max_credits' => null]);

        self::assertSame(204, $this->request('PATCH', '/admin/api/credit-rates', $this->admin, ['settings' => ['per_usd' => 1100, 'fcfa_per_usd' => 600]])->getStatusCode());
        $stored = json_decode((string) $this->connection()->fetchOne("SELECT value FROM `option` WHERE `key` = 'credits'"), true);
        self::assertEquals(['per_usd' => 1100, 'default_margin' => 20, 'fcfa_per_usd' => 600], $stored);
        self::assertSame(2, (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM credit_rate_change WHERE line_key = '*'"));

        self::assertSame(400, $this->request('PATCH', '/admin/api/credit-rates', $this->admin, ['settings' => ['per_usd' => -1]])->getStatusCode());
        self::assertSame(204, $this->request('PATCH', '/admin/api/credit-rates', $this->admin, ['key' => 'storage:gb_month', 'margin' => 40])->getStatusCode());
        self::assertSame(400, $this->request('PATCH', '/admin/api/credit-rates', $this->admin, ['key' => 'nothing', 'margin' => 40])->getStatusCode());

        $owner = $this->company('rates')->owner;
        self::assertContains($this->request('GET', '/admin/api/credit-rates', $owner)->getStatusCode(), [401, 403, 404]);
        self::assertContains($this->request('PATCH', '/admin/api/credit-rates', $owner, ['key' => 'storage:gb_month', 'margin' => 0])->getStatusCode(), [401, 403, 404]);
    }

    /** 1000 credits a dollar, 20 % of margin, 600 francs a dollar: as the founder would set them. */
    private function rates(): CreditRates
    {
        return new CreditRates($this->em(), $this->service(AiModels::class), $this->service(OpenRouterCatalog::class), 1000, 20, 600);
    }
}
