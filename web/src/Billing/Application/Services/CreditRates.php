<?php

declare(strict_types=1);

namespace Billing\Application\Services;

use Ai\Application\AiModels;
use Ai\Infrastructure\OpenRouterCatalog;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Learning\Application\ComposioConnector;
use Throwable;

/**
 * Costs and credits (crédit unifié, PR 2): every paid service of the platform, its real cost in dollars, and the
 * price in credits the founder draws from it, as the calculator of Aikeedo: price = cost × (1 + m / (1 − m)) under
 * 100 % of margin, cost × (1 + m) from 100 %; credits = price × credits per dollar. A line can carry its own margin,
 * a cost typed by the founder, or a price frozen in credits that no later cost moves. Every change is journaled.
 *
 * The costs come from three places: the catalog of OpenRouter (refreshed after a day; the new Claude models too), the grid below (the prices
 * written in the code, with the day they were read), and the settings (Composio). A line whose cost is the real
 * cost billed by the provider (video, music, films) costs 1 $ the dollar: only its margin counts.
 */
final class CreditRates
{
    /** A million tokens, the unit of a price of text. */
    private const MILLION = 1_000_000;

    /**
     * The grid: [group, label, unit size, unit name, cost in $ for that unit or null when unknown, day read or null].
     * The founder types any missing cost on the screen; his cost wins over the grid.
     *
     * @var array<string,array{0:string,1:string,2:int,3:string,4:?float,5:?string}>
     */
    private const GRID = [
        'anthropic/claude-sonnet-5-5:input' => ['text', 'Claude Sonnet 5.5 — entrée', self::MILLION, 'tokens', 2.0, '2026-11-02'],
        'anthropic/claude-sonnet-5-5:output' => ['text', 'Claude Sonnet 5.5 — sortie', self::MILLION, 'tokens', 10.0, '2026-11-02'],
        'anthropic/claude-sonnet-5-5:cache_read' => ['text', 'Claude Sonnet 5.5 — cache lu', self::MILLION, 'tokens', 0.1, '2026-12-23'],
        'anthropic/claude-sonnet-5-5:cache_write' => ['text', 'Claude Sonnet 5.5 — cache écrit', self::MILLION, 'tokens', 2.5, '2026-11-02'],
        'anthropic/claude-haiku-5-5:input' => ['text', 'Claude Haiku 5.5 — entrée', self::MILLION, 'tokens', 0.1, '2026-11-02'],
        'anthropic/claude-haiku-5-5:output' => ['text', 'Claude Haiku 5.5 — sortie', self::MILLION, 'tokens', 0.5, '2026-11-02'],
        'anthropic/claude-haiku-5-5:cache_read' => ['text', 'Claude Haiku 5.5 — cache lu', self::MILLION, 'tokens', 0.01, '2026-11-02'],
        'anthropic/claude-haiku-5-5:cache_write' => ['text', 'Claude Haiku 5.5 — cache écrit', self::MILLION, 'tokens', 0.125, '2026-11-02'],
        // A request that reads more than 100,000 tokens is paid at these prices, all of it (CreditMeter::LONG_PROMPT).
        'anthropic/claude-haiku-5-5:long:input' => ['text', 'Claude Haiku 5.5, longue conversation — entrée', self::MILLION, 'tokens', 0.5, '2026-12-24'],
        'anthropic/claude-haiku-5-5:long:output' => ['text', 'Claude Haiku 5.5, longue conversation — sortie', self::MILLION, 'tokens', 2.5, '2026-12-24'],
        'anthropic/claude-haiku-5-5:long:cache_read' => ['text', 'Claude Haiku 5.5, longue conversation — cache lu', self::MILLION, 'tokens', 0.05, '2026-12-24'],
        'anthropic/claude-haiku-5-5:long:cache_write' => ['text', 'Claude Haiku 5.5, longue conversation — cache écrit', self::MILLION, 'tokens', 0.625, '2026-12-24'],
        'anthropic/claude-opus-5-5:input' => ['text', 'Claude Opus 5.5 — entrée', self::MILLION, 'tokens', 4.0, '2026-11-02'],
        'anthropic/claude-opus-5-5:output' => ['text', 'Claude Opus 5.5 — sortie', self::MILLION, 'tokens', 20.0, '2026-11-02'],
        'anthropic/claude-opus-5-5:cache_read' => ['text', 'Claude Opus 5.5 — cache lu', self::MILLION, 'tokens', 0.2, '2026-12-23'],
        'anthropic/claude-opus-5-5:cache_write' => ['text', 'Claude Opus 5.5 — cache écrit', self::MILLION, 'tokens', 5.0, '2026-11-02'],
        'anthropic/claude-fable-5-2:input' => ['text', 'Claude Fable 5.2 — entrée', self::MILLION, 'tokens', 8.0, '2026-12-11'],
        'anthropic/claude-fable-5-2:output' => ['text', 'Claude Fable 5.2 — sortie', self::MILLION, 'tokens', 40.0, '2026-12-11'],
        'anthropic/claude-fable-5-2:cache_read' => ['text', 'Claude Fable 5.2 — cache lu', self::MILLION, 'tokens', 0.2, '2026-12-11'],
        'anthropic/claude-fable-5-2:cache_write' => ['text', 'Claude Fable 5.2 — cache écrit', self::MILLION, 'tokens', 10.0, '2026-12-11'],
        'anthropic/web_search:search' => ['text', 'Recherche web de l’agent (en plus du texte lu)', 1000, 'recherches', 10.0, '2026-12-24'],
        'openai/gpt-6.3-astra:input' => ['text', 'GPT-6.3 Astra (Visionnage vidéo) — entrée', self::MILLION, 'tokens', 8.0, '2026-12-14'],
        'openai/gpt-6.3-astra:cache_read' => ['text', 'GPT-6.3 Astra (Visionnage vidéo) — cache lu', self::MILLION, 'tokens', 0.4, '2026-12-14'],
        'openai/gpt-6.3-astra:output' => ['text', 'GPT-6.3 Astra (Visionnage vidéo) — sortie', self::MILLION, 'tokens', 40.0, '2026-12-14'],
        'openai/gpt-realtime-2.1-mini:text_in' => ['voice', 'Narration (Realtime mini) — texte lu', self::MILLION, 'tokens', 0.6, '2026-11-01'],
        'openai/gpt-realtime-2.1-mini:text_in_cached' => ['voice', 'Narration (Realtime mini) — texte en cache', self::MILLION, 'tokens', 0.06, '2026-11-01'],
        'openai/gpt-realtime-2.1-mini:audio_out' => ['voice', 'Narration (Realtime mini) — voix produite', self::MILLION, 'tokens', 20.0, '2026-11-01'],
        'openai/gpt-realtime-2.1-mini:text_out' => ['voice', 'Narration (Realtime mini) — texte produit', self::MILLION, 'tokens', 2.4, '2026-11-01'],
        'openai/gpt-4o-mini-tts:minute' => ['voice', 'Narration (anciens modèles, gpt-4o-mini-tts)', 1, 'minute', 0.015, null],
        // 0.05 $ a minute, and the second model, which thinks and calls the tools: 0.001 to 0.004 $ in real calls.
        'openai/gpt-live-1.1:minute' => ['voice', 'Vocal du chat et Agents Live (gpt-live-1.1)', 1, 'minute', 0.055, '2026-12-24'],
        // Billed by the token, all that was said before again at each turn: 0.06 to 0.13 $ a minute in real calls.
        'google/gemini-4-live:minute' => ['voice', 'Vocal en direct Google (Gemini 4 Live)', 1, 'minute', 0.12, '2026-12-24'],
        'elevenlabs/convai:minute' => ['voice', 'Vocal en direct ElevenLabs (Conversational AI)', 1, 'minute', 0.10, '2026-12-09'],
        'openai/gpt-4o-mini-transcribe:minute' => ['voice', 'Transcription de la voix en direct', 1, 'minute', 0.003, '2026-12-09'],
        'elevenlabs:characters' => ['voice', 'ElevenLabs', 1000, 'caractères', 0.24, '2026-12-09'],
        // Gemini TTS (06/12): Google doubles these prices on 1 January 2027 (1 $ and 18 $, 1 $ and 12 $).
        'google/gemini-3.8-flash-tts:text_in' => ['voice', 'Voix off Google (Gemini Flash) — texte lu', self::MILLION, 'tokens', 0.5, '2026-12-06'],
        'google/gemini-3.8-flash-tts:audio_out' => ['voice', 'Voix off Google (Gemini Flash) — voix produite', self::MILLION, 'tokens', 9.0, '2026-12-06'],
        'google/gemini-3.8-flash-lite-tts:text_in' => ['voice', 'Voix off Google (Gemini Flash-Lite) — texte lu', self::MILLION, 'tokens', 0.5, '2026-12-06'],
        'google/gemini-3.8-flash-lite-tts:audio_out' => ['voice', 'Voix off Google (Gemini Flash-Lite) — voix produite', self::MILLION, 'tokens', 6.0, '2026-12-06'],
        'openai/whisper-1:minute' => ['files', 'Transcription des fichiers (Whisper)', 1, 'minute', 0.006, null],
        'openai/text-embedding-3-small:input' => ['files', 'Recherche dans la base de connaissances (embeddings)', self::MILLION, 'tokens', 0.02, null],
        'openai/text-embedding-3-large:input' => ['files', 'Recherche dans la base de connaissances (OpenAI, grand modèle)', self::MILLION, 'tokens', 0.13, null],
        'google/gemini-embedding-2:input' => ['files', 'Recherche dans la base de connaissances (Gemini)', self::MILLION, 'tokens', 0.20, '2026-12-28'],
        'openai/gpt-image:image' => ['media', 'Images (forfait : générateur de secours ou coût non annoncé)', 1, 'image', 0.04, '2026-12-09'],
        'real:image' => ['media', 'Images (coût réel facturé)', 1, '$ facturé', 1.0, null],
        'real:video' => ['media', 'Vidéos (coût réel facturé)', 1, '$ facturé', 1.0, null],
        'real:music' => ['media', 'Musique (coût réel facturé)', 1, '$ facturé', 1.0, null],
        'real:film' => ['media', 'Films de l’atelier (coût réel facturé)', 1, '$ facturé', 1.0, null],
        'real:video_reading' => ['text', 'Lecture des vidéos (coût réel facturé)', 1, '$ facturé', 1.0, null],
        'storage:gb_month' => ['platform', 'Stockage des fichiers', 1, 'Go par mois', 0.015, null],
        'email:message' => ['platform', 'E-mails envoyés', 1000, 'e-mails', 0.40, '2026-12-09'],
        'browser:cloud_capture:minute' => ['platform', 'Capture web cloud (navigateur isolé)', 1, 'minute', 0.04, '2026-12-07'],
        'browser:mirror_n2:minute' => ['platform', 'Bac à sable Mirror Niveau 2 (navigateur éphémère)', 1, 'minute', 0.06, '2026-12-08'],
        'mcp:call' => ['platform', 'Serveur MCP externe (appel outil)', 1000, 'appels', 1.0, '2026-12-08'],
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private AiModels $models,
        private OpenRouterCatalog $catalog,
        #[Inject('option.credits.per_usd')]
        private mixed $perUsd = null,
        #[Inject('option.credits.default_margin')]
        private mixed $defaultMargin = null,
        #[Inject('option.credits.fcfa_per_usd')]
        private mixed $fcfaPerUsd = null,
        #[Inject('option.composio.price_per_call_usd')]
        private mixed $composioPrice = null,
        #[Inject('option.billing.custom_credits.enabled')]
        private mixed $customEnabled = null,
    ) {
    }

    /** Price from cost: Aikeedo's rule, the margin in percent. */
    /**
     * The one rate of a credit (audit du 06/12): credits per unit of the currency, as the plans are read. A pack is
     * priced by the founder; any amount bought is at this rate. Null while the two settings are not both set.
     */
    public function perCurrencyUnit(): ?float
    {
        $settings = $this->settings();

        return $settings['per_usd'] === null || !$settings['fcfa_per_usd'] ? null : $settings['per_usd'] / $settings['fcfa_per_usd'];
    }

    /** The rate at which the owner buys any amount of credits: the one rate, while « any amount » is on. */
    public function customRate(): ?float
    {
        $rate = $this->perCurrencyUnit();

        return $this->customEnabled && $rate > 0 ? $rate : null;
    }

    public static function priced(float $cost, float $margin): float
    {
        $m = $margin / 100;

        return $m < 1 ? $cost * (1 + $m / (1 - $m)) : $cost * (1 + $m);
    }

    /** @return array{per_usd:?float,default_margin:float,fcfa_per_usd:?float} */
    public function settings(): array
    {
        $number = static fn(mixed $v): ?float => is_numeric($v) && (float) $v > 0 ? (float) $v : null;

        return [
            'per_usd' => $number($this->perUsd),
            'default_margin' => is_numeric($this->defaultMargin) && (float) $this->defaultMargin >= 0 ? (float) $this->defaultMargin : 20.0,
            'fcfa_per_usd' => $number($this->fcfaPerUsd),
        ];
    }

    /**
     * Every line, in order: its cost and where it comes from, the margin, and the credits for its unit.
     *
     * @return list<array<string,mixed>>
     */
    public function lines(): array
    {
        $settings = $this->settings();
        $set = $this->stored();
        $lines = [];
        foreach ($this->sources() as $key => $line) {
            $own = $set[$key] ?? null;
            $cost = $own !== null && $own['cost_usd'] !== null ? (float) $own['cost_usd'] : $line['cost'];
            $margin = $own !== null && $own['margin'] !== null ? (float) $own['margin'] : null;
            $frozen = $own !== null && $own['frozen_credits'] !== null ? (float) $own['frozen_credits'] : null;
            $computed = $cost === null || $settings['per_usd'] === null
                ? null
                : self::priced($cost, $margin ?? $settings['default_margin']) * $settings['per_usd'];
            $lines[] = [
                'key' => $key,
                'group' => $line['group'],
                'label' => $line['label'],
                'unit_size' => $line['size'],
                'unit' => $line['unit'],
                'cost_usd' => $cost,
                'source' => $own !== null && $own['cost_usd'] !== null ? 'manual' : $line['source'],
                'auto_cost_usd' => $line['cost'],
                'checked_at' => $own !== null && $own['cost_usd'] !== null ? $own['cost_checked_at'] : $line['checked'],
                'margin' => $margin,
                'frozen' => $frozen !== null,
                'credits' => $frozen ?? $computed,
                'computed_credits' => $computed,
            ];
        }

        return $lines;
    }

    /**
     * Credits for a quantity of a line's unit (tokens, minutes, dollars billed…); null when the line has no price yet.
     */
    public function creditsFor(string $key, float $quantity): ?float
    {
        foreach ($this->lines() as $line) {
            if ($line['key'] === $key) {
                return $line['credits'] === null ? null : $quantity / $line['unit_size'] * $line['credits'];
            }
        }

        return null;
    }

    /**
     * What a plan gives against what it could give: the credits of one month of its price, at the founder's rates.
     *
     * @return list<array<string,mixed>>
     */
    public function plans(): array
    {
        $settings = $this->settings();
        $rows = [];
        foreach ($this->em->getRepository(PlanEntity::class)->findBy([], ['title.value' => 'ASC']) as $plan) {
            $price = $plan->getPrice()->value;
            // Annual subscriptions renew credits every 30 days (365 / 30 = 12.1667 windows/year).
            $max = static fn(int $price): ?float => $settings['per_usd'] === null || $settings['fcfa_per_usd'] === null
                ? null
                : $price / ($plan->getBillingCycle() === BillingCycle::YEARLY ? WorkspaceProfitability::ANNUAL_WINDOWS : 1.0) / $settings['fcfa_per_usd'] * $settings['per_usd'];
            $rows[] = [
                'id' => (string) $plan->getId(),
                'title' => $plan->getTitle()->value,
                'tier' => $plan->getTier(),
                'cycle' => $plan->getBillingCycle()->value,
                'status' => $plan->getStatus()->value,
                'price' => $price,
                'creator_credits' => $plan->getCreatorCredits(),
                'learner_credits' => $plan->getLearnerCredits(),
                'learner_price' => $plan->getLearnerSeatPrice(),
                'max_credits' => $max($price),
                'learner_max_credits' => $max($plan->getLearnerSeatPrice()),
            ];
        }

        return $rows;
    }

    /**
     * The founder changes a line: a cost of his own (null gives the line back its automatic cost), a margin (null
     * for the default one), or freezes it at its credits of now (false lets it follow the cost again).
     *
     * @param array{cost_usd?:?float,margin?:?float,frozen?:bool} $changes
     */
    public function change(string $key, array $changes, ?string $userId): void
    {
        $line = null;
        foreach ($this->lines() as $one) {
            if ($one['key'] === $key) {
                $line = $one;
            }
        }
        if ($line === null) {
            throw new InvalidArgumentException('This line does not exist.');
        }
        $own = $this->stored()[$key] ?? ['cost_usd' => null, 'cost_checked_at' => null, 'margin' => null, 'frozen_credits' => null];
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $after = $own;

        if (array_key_exists('cost_usd', $changes)) {
            $after['cost_usd'] = $changes['cost_usd'];
            $after['cost_checked_at'] = $changes['cost_usd'] === null ? null : $now;
        }
        if (array_key_exists('margin', $changes)) {
            $after['margin'] = $changes['margin'];
        }
        if (array_key_exists('frozen', $changes)) {
            if ($changes['frozen'] && $line['credits'] === null) {
                throw new InvalidArgumentException('A line without a price cannot be frozen.');
            }
            $after['frozen_credits'] = $changes['frozen'] ? ($own['frozen_credits'] ?? $line['credits']) : null;
        }

        $db = $this->em->getConnection();
        $db->transactional(function () use ($db, $key, $own, $after, $userId, $now): void {
            $db->executeStatement(
                'REPLACE INTO credit_rate (line_key, cost_usd, cost_checked_at, margin, frozen_credits) VALUES (?, ?, ?, ?, ?)',
                [$key, $after['cost_usd'], $after['cost_checked_at'], $after['margin'], $after['frozen_credits']],
            );
            foreach (['cost_usd', 'margin', 'frozen_credits'] as $field) {
                $this->journal($key, $field, $own[$field], $after[$field], $userId, $now);
            }
        });
    }

    /** A change of the settings, journaled like a line's, under the key « * ». */
    public function journalSettings(array $before, array $after, ?string $userId): void
    {
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        foreach ($after as $field => $value) {
            $this->journal('*', (string) $field, $before[$field] ?? null, $value, $userId, $now);
        }
    }

    /** @return list<array<string,mixed>> The last changes, latest first. */
    public function journalEntries(int $limit = 50): array
    {
        return array_map(
            static fn(array $r): array => $r + ['user' => $r['user_name'] ?? null],
            $this->em->getConnection()->fetchAllAssociative(
                'SELECT c.line_key, c.field, c.before_value, c.after_value, c.created_at, '
                . "TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name "
                . 'FROM credit_rate_change c LEFT JOIN `user` u ON u.id = c.user_id ORDER BY c.id DESC LIMIT ' . max(1, $limit),
            ),
        );
    }

    private function journal(string $key, string $field, mixed $before, mixed $after, ?string $userId, string $now): void
    {
        $text = static fn(mixed $v): ?string => $v === null ? null : rtrim(rtrim(number_format((float) $v, 8, '.', ''), '0'), '.');
        if ($text($before) === $text($after)) {
            return;
        }
        $this->em->getConnection()->executeStatement(
            'INSERT INTO credit_rate_change (line_key, user_id, field, before_value, after_value, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$key, $userId === null ? null : hex2bin(str_replace('-', '', $userId)), $field, $text($before), $text($after), $now],
        );
    }

    /** @return array<string,array{cost_usd:?string,cost_checked_at:?string,margin:?string,frozen_credits:?string}> */
    private function stored(): array
    {
        $rows = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT * FROM credit_rate') as $row) {
            $rows[(string) $row['line_key']] = $row;
        }

        return $rows;
    }

    /**
     * Every line with its automatic cost: the grid, Composio from its setting, and each model of OpenRouter the
     * founder added (its prices per token, from the catalog).
     *
     * @return array<string,array{group:string,label:string,size:int,unit:string,cost:?float,source:string,checked:?string}>
     */
    private function sources(): array
    {
        $lines = [];
        /** @var array<string,array{0:string,1:string,2:int,3:string,4:?float,5:?string}> $grid A cost may be unknown, as GRID says. */
        $grid = self::GRID;
        foreach ($grid as $key => [$group, $label, $size, $unit, $cost, $checked]) {
            $lines[$key] = ['group' => $group, 'label' => $label, 'size' => $size, 'unit' => $unit, 'cost' => $cost, 'source' => $cost === null ? 'missing' : 'grid', 'checked' => $checked];
        }
        $lines['composio:call'] = [
            'group' => 'platform',
            'label' => 'Applications connectées (Composio)',
            'size' => 1,
            'unit' => 'appel',
            'cost' => is_numeric($this->composioPrice) ? (float) $this->composioPrice : ComposioConnector::DEFAULT_PRICE_PER_CALL,
            'source' => 'setting',
            'checked' => null,
        ];

        try {
            $catalog = $this->catalog->all();
            $checked = isset($catalog['fetched_at']) ? date('Y-m-d H:i:s', (int) $catalog['fetched_at']) : null;
        } catch (Throwable) {
            $checked = null;
        }
        foreach ($this->models->all() as $model) {
            $prices = $model->getFacts()['prices'] ?? [];
            if ($model->getProvider() !== 'anthropic' && $model->getType() === 'llm') {
                try {
                    $prices = $this->catalog->find(($model->getProvider() === 'openai' ? 'openai/' : '') . $model->getModelKey())['prices'] ?? $prices;
                } catch (Throwable) {
                    // Those kept with the model.
                }
                // A model that says no price for its cache is read again at the price of its input, never for free.
                $prices['cache_read'] ??= $prices['prompt'] ?? null;
                $prices['cache_write'] ??= $prices['prompt'] ?? null;
            } elseif ($model->getProvider() !== 'anthropic' || isset($lines['anthropic/' . $model->getModelKey() . ':input'])) {
                // Only the Claude models that came after the grid (`ClaudeCatalog`) are at the prices of the catalog.
                continue;
            }
            foreach (['prompt' => ['input', 'entrée'], 'completion' => ['output', 'sortie'], 'cache_read' => ['cache_read', 'cache lu'], 'cache_write' => ['cache_write', 'cache écrit']] as $part => [$name, $word]) {
                $price = is_numeric($prices[$part] ?? null) ? (float) $prices[$part] * self::MILLION : null;
                // The grid keeps the lines it already has.
                $lines[$model->getProvider() . '/' . $model->getModelKey() . ':' . $name] ??= [
                    'group' => 'text',
                    'label' => $model->getLabel() . ' — ' . $word,
                    'size' => self::MILLION,
                    'unit' => 'tokens',
                    'cost' => $price,
                    'source' => $price === null ? 'missing' : 'openrouter',
                    'checked' => $checked,
                ];
            }
        }

        return $lines;
    }
}
