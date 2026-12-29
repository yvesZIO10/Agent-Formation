<?php

declare(strict_types=1);

namespace Ai\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;

/**
 * A model the platform offers, of any type: chosen by the administrator in
 * the catalog of OpenRouter, or Claude, reached directly at Anthropic. The
 * plans then say which models their companies see (lot 3).
 *
 * The facts of the catalog (modalities, prices, efforts) are copied when the
 * model is added, and refreshed with the catalog; label, description and the
 * efforts offered are the administrator's.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ai_model')]
#[ORM\UniqueConstraint(columns: ['provider', 'model_key'])]
class AiModelEntity
{
    public const PROVIDERS = ['anthropic', 'openrouter', 'openai'];

    /** What a model produces, from the output modalities of the catalog. */
    public const TYPES = ['llm', 'image', 'embedding', 'speech', 'transcription', 'video', 'rerank', 'other'];

    /** Every effort a model can take, from the lightest to the deepest. */
    public const EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $provider;

    /** The id of the provider: `claude-sonnet-5-5`, `openai/gpt-6.1-terra`. */
    #[ORM\Column(name: 'model_key', type: Types::STRING, length: 191)]
    private string $modelKey;

    #[ORM\Column(type: Types::STRING, length: 16)]
    private string $type;

    /** The name of the catalog, and the one the creators read. */
    #[ORM\Column(type: Types::STRING, length: 200)]
    private string $name;

    #[ORM\Column(type: Types::STRING, length: 200, nullable: true)]
    private ?string $label = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /** @var array<string,mixed> modalities, context, prices, tools, endpoints, reasoning, zdr */
    #[ORM\Column(type: Types::JSON)]
    private array $facts;

    /** @var list<string> The efforts offered to the creators, among those the model takes. */
    #[ORM\Column(type: Types::JSON)]
    private array $efforts = [];

    #[ORM\Column(name: 'default_effort', type: Types::STRING, length: 16, nullable: true)]
    private ?string $defaultEffort = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $enabled = true;

    /** @var list<string>|null The plans that offer it, by id; null: every plan. */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $plans = null;

    #[ORM\Column(type: Types::INTEGER)]
    private int $position = 0;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /** @param array<string,mixed> $facts */
    public function __construct(string $provider, string $modelKey, string $type, string $name, array $facts)
    {
        $this->id = new Id();
        $this->provider = in_array($provider, self::PROVIDERS, true) ? $provider : 'openrouter';
        $this->modelKey = $modelKey;
        $this->type = in_array($type, self::TYPES, true) ? $type : 'other';
        $this->name = mb_substr($name, 0, 200);
        $this->facts = $facts;
        $this->efforts = $this->supportedEfforts();
        $this->defaultEffort = $facts['reasoning']['default_effort'] ?? ($this->efforts === [] ? null : (in_array('medium', $this->efforts, true) ? 'medium' : $this->efforts[0]));
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getModelKey(): string
    {
        return $this->modelKey;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** What the creators read. */
    public function getLabel(): string
    {
        return $this->label ?: $this->name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    /** @return array<string,mixed> */
    public function getFacts(): array
    {
        return $this->facts;
    }

    /** @param array<string,mixed> $facts A fresher reading of the catalog. */
    public function refresh(array $facts): void
    {
        $this->facts = $facts;
        $this->efforts = array_values(array_intersect($this->efforts, $this->supportedEfforts()));
    }

    /**
     * Whether the conversation can talk with it: text out, tools, the Messages API. A model that also draws (« image »
     * among its outputs, as Nano Banana) is an image maker, never a voice of the chat.
     */
    public function canConverse(): bool
    {
        return $this->type === 'llm' && ($this->facts['tools'] ?? false) && ($this->facts['messages_api'] ?? false)
            && !in_array('image', (array) ($this->facts['output'] ?? []), true);
    }

    /**
     * The thinking to ask for when the caller wants none: each Claude has its own way to turn it off, and some have
     * none. Null: it cannot be turned off. Before the first reading of the catalog, what the caller wanted.
     */
    public function thinkingOff(string $wanted): ?string
    {
        $types = $this->facts['thinking'] ?? null;
        if (!is_array($types)) {
            return $wanted;
        }

        return array_values(array_intersect([$wanted, 'disabled', 'between_tools'], $types))[0] ?? null;
    }

    /** @return list<string> */
    public function supportedEfforts(): array
    {
        return self::ordered((array) ($this->facts['reasoning']['supported_efforts'] ?? []));
    }

    /**
     * How this level is asked in a Messages request. OpenRouter refuses the two lowest there (400, seen 28/12/2026):
     * the thinking is turned off, or put at its lowest.
     *
     * @return array<string,mixed>
     */
    public function asking(string $effort): array
    {
        if ($this->provider === 'openrouter' && $effort === 'none') {
            return ['thinking' => ['type' => 'disabled']];
        }

        return ['output_config' => ['effort' => $this->provider === 'openrouter' && $effort === 'minimal' ? 'low' : $effort]];
    }

    /** The least a model that is not Claude can think: not at all (`none`), else its lowest level. Null: it does not reason. */
    public function leastEffort(): ?string
    {
        $reasoning = $this->facts['reasoning'] ?? null;
        if ($this->provider === 'openrouter' && is_array($reasoning) && !($reasoning['mandatory'] ?? false)) {
            return 'none';
        }

        return $this->supportedEfforts()[0] ?? null;
    }

    /** @return list<string> */
    public function getEfforts(): array
    {
        return self::ordered($this->efforts);
    }

    /**
     * From the lightest effort to the deepest: OpenRouter lists them in any order.
     *
     * @param array<mixed> $efforts
     * @return list<string>
     */
    private static function ordered(array $efforts): array
    {
        return array_values(array_intersect(self::EFFORTS, $efforts));
    }

    public function getDefaultEffort(): ?string
    {
        return $this->defaultEffort;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /** @return list<string>|null */
    public function getPlans(): ?array
    {
        return $this->plans;
    }

    /** @param list<string>|null $plans */
    public function offerTo(?array $plans): void
    {
        $this->plans = $plans === null ? null : array_values(array_unique(array_map('strval', $plans)));
    }

    public function isOfferedTo(?string $planId): bool
    {
        return $this->enabled && $planId !== null && ($this->plans === null || in_array($planId, $this->plans, true));
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * What the administrator sets. Efforts outside what the model takes are dropped.
     *
     * @param list<string>|null $efforts
     */
    public function configure(?string $label, ?string $description, ?bool $enabled, ?array $efforts, ?string $defaultEffort, ?int $position): void
    {
        if ($label !== null) {
            $this->label = trim($label) === '' ? null : mb_substr(trim($label), 0, 200);
        }
        if ($description !== null) {
            $this->description = trim($description) === '' ? null : trim($description);
        }
        if ($enabled !== null) {
            $this->enabled = $enabled;
        }
        if ($efforts !== null) {
            $this->efforts = array_values(array_intersect($this->supportedEfforts(), $efforts));
        }
        if ($defaultEffort !== null || $efforts !== null) {
            $this->defaultEffort = in_array($defaultEffort, $this->efforts, true) ? $defaultEffort : ($this->efforts[0] ?? null);
        }
        if ($position !== null) {
            $this->position = $position;
        }
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
