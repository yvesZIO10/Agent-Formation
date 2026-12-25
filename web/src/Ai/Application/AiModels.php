<?php

declare(strict_types=1);

namespace Ai\Application;

use Ai\Domain\Entities\AiModelEntity;
use Ai\Infrastructure\OpenRouterCatalog;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Shared\Domain\ProviderNames;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The models of the platform. Claude is always there, reached at Anthropic
 * and kept up to date by `ClaudeCatalog`; the rest comes from the catalog of OpenRouter, added by the administrator.
 */
class AiModels
{
    /** Claude, direct: what the conversation used before the catalog. */
    private const CLAUDE = [
        ['claude-haiku-5-5', 'Claude Haiku 5.5', 10],
        ['claude-sonnet-5-5', 'Claude Sonnet 5.5', 20],
        ['claude-opus-5-5', 'Claude Opus 5.5', 30],
        // Thinking always on: never the fast role, whose helpers turn thinking off.
        ['claude-fable-5-2', 'Claude Fable 5.2', 40],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private OpenRouterCatalog $catalog,
    ) {
    }

    /** @return list<AiModelEntity> Every model added, Claude first. */
    public function all(): array
    {
        $this->ensureClaude();

        return $this->em->getRepository(AiModelEntity::class)->findBy([], ['position' => 'ASC', 'name' => 'ASC']);
    }

    public function find(string $provider, string $key): ?AiModelEntity
    {
        $this->ensureClaude();

        return $this->em->getRepository(AiModelEntity::class)->findOneBy(['provider' => $provider, 'modelKey' => $key]);
    }

    /**
     * What a company sees: the models offered, enabled, offered by its plan.
     * No subscription, no model: the server and the picker say the same.
     *
     * @return list<AiModelEntity>
     */
    public function offeredTo(WorkspaceEntity $workspace, ?string $type = null): array
    {
        $snapshot = $workspace->getEntitledSubscription()?->getPlan();
        $plan = $snapshot?->getPlan();
        $planId = $plan === null ? null : (string) $plan->getId();
        $planConfig = $snapshot?->getResolvedConfig();

        return array_values(array_filter(
            $this->all(),
            static fn(AiModelEntity $m): bool => $m->isOfferedTo($planId)
                && ($planConfig === null || $planConfig->allowsModel($m->getModelKey()))
                && ($type === null || $m->getType() === $type),
        ));
    }

    /** The places of the picker: the newest version offered of each line takes its own. */
    private const PLACES = ['haiku' => 'demobox-fast', 'sonnet' => 'demobox-standard', 'opus' => 'demobox-deep', 'fable' => 'demobox-fable'];

    /**
     * The models that can converse, by the key clients read: neutral, never the name of a supplier. A thread
     * that keeps `demobox-standard` follows the newest Sonnet; an older version stays under a key of its own.
     *
     * @param list<AiModelEntity> $offered
     * @return array<string,AiModelEntity> In the order given.
     */
    public static function byPublicKey(array $offered): array
    {
        $offered = array_filter($offered, static fn(AiModelEntity $m): bool => $m->canConverse());
        $newest = [];
        foreach ($offered as $model) {
            [$line, $version] = self::version($model);
            if ($line !== null && (!isset($newest[$line]) || version_compare($version, $newest[$line][0], '>'))) {
                $newest[$line] = [$version, $model];
            }
        }

        $keyed = [];
        foreach ($offered as $model) {
            [$line] = self::version($model);
            $key = $line !== null && $newest[$line][1] === $model
                ? self::PLACES[$line]
                : 'demobox-model-' . substr(sha1($model->getModelKey()), 0, 10);
            $keyed[$key] = $model;
        }

        return $keyed;
    }

    /** @return array{?string, string} `claude-haiku-4-5-20251001` is the version 4.5 of the line haiku. */
    private static function version(AiModelEntity $model): array
    {
        $lines = implode('|', array_keys(self::PLACES));
        if ($model->getProvider() !== 'anthropic' || !preg_match("/\\Aclaude-($lines)-(\\d+(?:-\\d{1,2})?)(?:-\\d{8})?\\z/", $model->getModelKey(), $m)) {
            return [null, ''];
        }

        return [$m[1], str_replace('-', '.', $m[2])];
    }

    /**
     * Whom a model asks for a second opinion: nobody (`none`), the model of this key, or by default the newest Opus.
     * The provider only takes a stronger model of its own and refuses the whole request for any other pair.
     */
    public function adviserOf(AiModelEntity $model, string $choice = ''): ?AiModelEntity
    {
        $enabled = array_values(array_filter($this->all(), static fn(AiModelEntity $m): bool => $m->isEnabled()));
        $adviser = $choice === ''
            ? self::byPublicKey($enabled)[self::PLACES['opus']] ?? null
            : array_find($enabled, static fn(AiModelEntity $m): bool => $m->getProvider() === 'anthropic' && $m->getModelKey() === $choice);
        if ($adviser === null) {
            return null;
        }
        $rank = array_flip(array_keys(self::PLACES));
        [[$asking], [$asked, $version]] = [self::version($model), self::version($adviser)];

        return $asking !== null && $asked !== null && version_compare($version, '5', '>=') && $rank[$asked] > $rank[$asking] ? $adviser : null;
    }

    public static function publicLabel(AiModelEntity $model, int $fallbackIndex = 1): string
    {
        // The model's own name may be shown, its supplier never (the founder, 11/12): « OpenAI: GPT-6.3 Astra »
        // from the catalog reads « GPT-6.3 Astra ».
        $name = trim((string) preg_replace(['/\A[^:]{1,40}:\s*/u', '/\AClaude\s+/iu'], '', $model->getLabel()));

        return $name !== '' ? $name : sprintf('DemoBox Modèle #%d', $fallbackIndex);
    }

    /** What the picker says of a model: nothing rather than a text that names its supplier. */
    public static function publicDescription(AiModelEntity $model): ?string
    {
        $description = trim((string) $model->getDescription());

        return $description === '' || ProviderNames::named($description) ? null : $description;
    }

    /**
     * The models that can watch a video, enabled: those the catalog says read it (OpenRouter's `input_modalities`).
     *
     * @return list<AiModelEntity>
     */
    public function videoReaders(): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn(AiModelEntity $m): bool => $m->isEnabled() && in_array('video', (array) ($m->getFacts()['input'] ?? []), true),
        ));
    }

    /** A model a company may use in its conversation, by its public or internal key: offered, and able to converse. */
    public function forConversation(WorkspaceEntity $workspace, string $key): ?AiModelEntity
    {
        $offered = self::byPublicKey($this->offeredTo($workspace, 'llm'));
        foreach ($offered as $model) {
            if ($model->getModelKey() === $key) {
                return $model;
            }
        }

        return $offered[$key] ?? null;
    }

    /** Adds a model of the OpenRouter catalog; adding it twice returns the first. */
    public function addFromCatalog(string $id): AiModelEntity
    {
        $existing = $this->find('openrouter', $id);
        if ($existing !== null) {
            return $existing;
        }
        $facts = $this->catalog->find($id);
        if ($facts === null) {
            throw new InvalidArgumentException("Ce modèle n'est pas dans le catalogue d'OpenRouter.");
        }
        $model = new AiModelEntity('openrouter', $id, $facts['type'], $facts['name'], $facts);
        $model->configure(null, $facts['description'] ?: null, true, null, null, 100);
        $this->em->persist($model);
        $this->em->flush();

        return $model;
    }

    /** The facts of the models added, read again from a fresh catalog. */
    public function refreshFromCatalog(): int
    {
        $count = 0;
        foreach ($this->all() as $model) {
            if ($model->getProvider() === 'openrouter' && ($facts = $this->catalog->find($model->getModelKey())) !== null) {
                $model->refresh($facts);
                $count++;
            }
        }
        $this->em->flush();

        return $count;
    }

    private function ensureClaude(): void
    {
        $repository = $this->em->getRepository(AiModelEntity::class);
        $added = false;
        foreach (self::CLAUDE as [$key, $name, $position]) {
            if ($repository->findOneBy(['provider' => 'anthropic', 'modelKey' => $key]) !== null) {
                continue;
            }
            $model = new AiModelEntity('anthropic', $key, 'llm', $name, [
                'id' => $key,
                'name' => $name,
                'provider' => 'anthropic',
                'type' => 'llm',
                'input' => ['text', 'image', 'file'],
                'output' => ['text'],
                'tools' => true,
                'messages_api' => true,
                // Claude takes `output_config.effort`; low, medium and high on all three.
                'reasoning' => ['supported_efforts' => ['low', 'medium', 'high'], 'default_effort' => 'medium'],
                'zdr' => false,
            ]);
            $model->configure(null, null, true, null, null, $position);
            $this->em->persist($model);
            $added = true;
        }
        if ($added) {
            $this->em->flush();
        }
    }
}
