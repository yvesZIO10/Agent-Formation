<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

require_once __DIR__ . '/AgentWorkTest.php';

/** The same, with a model of the other provider: cards, words written meanwhile, stop, pause, restarts, voice and costs do not depend on who answers. */
final class AgentWorkWithAnotherModelTest extends AgentWorkTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->openRouterModel();
    }

    protected function thread(): string
    {
        $id = parent::thread();
        $this->connection()->executeStatement("UPDATE conversation SET model = 'openai/gpt-test' WHERE id = UUID_TO_BIN(?)", [$id]);
        $this->em()->clear();

        return $id;
    }

    /** The start of a long thread is summed up by another model before the answer: the work counts all the company pays. */
    public function testTheSummaryOfALongThreadIsPartOfWhatItCosts(): void
    {
        $this->connection()->executeStatement("UPDATE ai_model SET facts = JSON_SET(facts, '$.context', 4000) WHERE model_key = 'openai/gpt-test'");
        $id = $this->thread();
        $this->answers([$this->text('Noté.'), $this->text('45 000 FCFA.')]);
        $this->world(['title' => '<summary>Tarif décidé : 45 000 FCFA.</summary>']);
        $this->say($id, 'Le tarif est de 45 000 FCFA. ' . str_repeat('Voici tout le reste. ', 400));
        $before = (float) $this->connection()->fetchOne('SELECT COALESCE(-SUM(amount), 0) FROM credit_entry');

        $this->priced(fn() => $this->say($id, 'Quel tarif ?'));

        self::assertStringContainsString('Tarif décidé', json_encode($this->streamed()[1]['messages'][0], JSON_UNESCAPED_UNICODE));
        $paid = (float) $this->connection()->fetchOne('SELECT -SUM(amount) FROM credit_entry') - $before;
        self::assertGreaterThan(0.0, $paid);
        self::assertEqualsWithDelta($paid, (float) $this->work($id)['credits_spent'], 0.001);
    }

    /** What only the first provider does: it runs tools itself, and hands a request over to another model. */
    public function testAnAnswerTheProviderPausesGoesOnAsItCame(): void
    {
        $this->say($this->thread(), 'Bonjour');

        [$sent] = $this->streamed();
        self::assertSame('openai/gpt-test', $sent['model']);
        self::assertSame([], array_filter($sent['tools'], static fn(array $tool): bool => isset($tool['type'])));
        self::assertArrayNotHasKey('fallbacks', $sent);
    }

    public function testARequestRefusedByMistakeGoesToAnotherModelWhenItCan(): void
    {
        $this->testAnAnswerTheProviderPausesGoesOnAsItCame();
    }
}
