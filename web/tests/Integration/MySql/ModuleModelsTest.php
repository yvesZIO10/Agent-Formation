<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Ai\Application\AiModels;
use Ai\Application\ModuleModels;
use Ai\Domain\Entities\AiModelEntity;
use Conversation\Domain\Entities\ConversationEntity;
use User\Domain\ValueObjects\Role;

/** Every module works with the model the back office gives it, and a thread keeps only the choices of its module. */
final class ModuleModelsTest extends ConversationTestCase
{
    public function testTheBackOfficeSetsTheModelOfEachModule(): void
    {
        $modules = $this->service(ModuleModels::class);
        $newest = $this->service(AiModels::class)->claude(null, 'opus');
        self::assertInstanceOf(AiModelEntity::class, $newest);
        self::assertSame(['model' => $newest->getModelKey(), 'provider' => 'anthropic', 'effort' => null], $modules->of(ModuleModels::FILM_ADVANCED), 'nothing set: the newest of its line');

        $root = $this->user('root@platform.test');
        $root->setRole(Role::ADMIN);
        $this->em()->flush();
        $save = fn(array $ai): int => $this->request('POST', '/admin/api/options', $root, ['ai' => $ai])->getStatusCode();
        self::assertSame(422, $save(['film_standard_model' => 'claude-haiku-5-5']), 'no Haiku for a film');
        $blind = new AiModelEntity('openai', 'gpt-6.2-sol', 'llm', 'GPT-6.2 Sol', ['tools' => true, 'messages_api' => true, 'input' => ['text']]);
        $this->em()->persist($blind);
        $seeing = new AiModelEntity('openai', 'gpt-6-luna', 'llm', 'GPT-6 Luna', ['tools' => true, 'messages_api' => true, 'input' => ['text', 'image'], 'prices' => ['prompt' => '0.0000001', 'completion' => '0.0000005']]);
        $this->em()->persist($seeing);
        $this->em()->flush();
        self::assertSame(422, $save(['capture_model' => 'gpt-6.2-sol']), 'it must see the screen');
        self::assertSame(422, $save(['film_advanced_model' => 'gpt-6-luna']), 'the films stay with Claude');
        self::assertSame(204, $save(['capture_model' => 'gpt-6-luna']));
        self::assertSame(['gpt-6-luna', 'openai'], array_values(array_slice($modules->of(ModuleModels::CAPTURE), 0, 2)));
        $prices = $modules->prices('gpt-6-luna', 'openai');
        self::assertNotNull($prices);
        self::assertGreaterThan(0, $prices['cache_write'], 'never read for free');
        self::assertSame(204, $save(['capture_model' => 'auto']));
        self::assertSame(422, $save(['capture_effort' => 'beaucoup']));
        self::assertSame(204, $save(['film_standard_model' => 'claude-opus-5-5', 'capture_guard_model' => 'claude-sonnet-5-5', 'capture_guard_effort' => 'low', 'quiz_model' => 'claude-sonnet-5-5']));

        self::assertSame('claude-opus-5-5', $modules->of(ModuleModels::FILM_STANDARD)['model']);
        $guard = $modules->of(ModuleModels::GUARD);
        self::assertSame('claude-sonnet-5-5', $guard['model']);
        self::assertContains($guard['effort'], ['low', null]);
        self::assertSame(['input', 'output', 'cache_read', 'cache_write'], array_keys($modules->prices('claude-opus-5-5') ?? []));

        $data = $this->json($this->request('GET', '/admin/api/settings', $root));
        self::assertNotContains(null, $data['fixed_models'], 'the models written in the code are shown');
        self::assertSame($newest->getModelKey(), $data['newest_claude']['opus']);
    }

    public function testLeavingAModuleForgetsItsChoices(): void
    {
        $thread = new ConversationEntity($this->a->workspace, $this->a->creator, 'Un film');
        $thread->useCreationMode('capsule');
        $thread->useAspectRatio('9:16');
        $thread->useTargetDurationS(30);
        $thread->useFilmQuality('advanced');
        $thread->useCreationMode('capsule');
        self::assertSame(['9:16', 30, 'advanced'], [$thread->getAspectRatio(), $thread->getTargetDurationS(), $thread->getFilmQuality()]);

        $thread->useCreationMode('tutorial');
        self::assertSame([null, null, 'standard'], [$thread->getAspectRatio(), $thread->getTargetDurationS(), $thread->getFilmQuality()]);
        $thread->useExecutionTarget('cloud');
        $thread->useCreationMode(null);
        self::assertSame('workstation', $thread->getExecutionTarget());
    }
}
