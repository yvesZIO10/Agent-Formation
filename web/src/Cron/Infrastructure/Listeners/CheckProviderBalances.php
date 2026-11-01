<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use Ai\Application\Services\ProviderAlerts;
use Cron\Domain\Events\CronEvent;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads, once an hour, the balance of the providers that give it (t23, 28/09):
 * fal (admin key), OpenRouter (management key, or the key's own limit) and
 * ElevenLabs (the plan's characters) and Firecrawl (the team's credits, 04/10). Anthropic and OpenAI give none: their
 * refusals are caught by their clients instead.
 */
final class CheckProviderBalances
{
    private const EVERY_SECONDS = 3300;
    public const DEFAULT_THRESHOLDS = ['fal' => 20.0, 'openrouter' => 10.0, 'elevenlabs' => 5000.0, 'firecrawl' => 500.0];

    public function __construct(
        private ProviderAlerts $alerts,
        private HttpClientInterface $http,
        private ModelRegistry $registry,
        #[Inject('option.falai.api_key')]
        private ?string $falKey = null,
        #[Inject('option.elevenlabs.api_key')]
        private ?string $elevenLabsKey = null,
        #[Inject('option.provider_balance')]
        private mixed $settings = null,
        #[Inject('option.web_research.firecrawl.api_key')]
        private ?string $firecrawlKey = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $states = $this->alerts->all();
        foreach (['fal', 'openrouter', 'elevenlabs', 'firecrawl'] as $provider) {
            if ((int) ($states[$provider]['read_at'] ?? 0) > time() - self::EVERY_SECONDS) { continue; }
            try { $this->{$provider}(); }
            catch (\Throwable $error) {
                // Stored in English and translated where shown (04/10: French on an English screen).
                error_log('provider balance ' . $provider . ': ' . $error->getMessage());
                $this->alerts->unreadable($provider, 'The balance could not be read.');
            }
        }
    }

    private function fal(): void
    {
        $key = $this->setting('fal_admin_api_key') ?: (string) $this->falKey;
        if ($key === '') { return; }
        $response = $this->http->request('GET', 'https://api.fal.ai/v1/account/billing', ['query' => ['expand' => 'credits'],
            'headers' => ['Authorization' => 'Key ' . $key], 'timeout' => 15]);
        $body = $response->toArray(false);
        if ($response->getStatusCode() !== 200) {
            $said = (string) (is_string($body['detail'] ?? null) ? $body['detail'] : '');
            if (stripos($said, 'exhausted balance') !== false) { $this->alerts->exhausted('fal', $said); return; }
            $this->alerts->unreadable('fal', 'A fal admin key (ADMIN scope) is needed to read the balance.');
            return;
        }
        $this->alerts->balance('fal', (float) ($body['credits']['current_balance'] ?? 0), 'USD', $this->threshold('fal'));
    }

    private function openrouter(): void
    {
        $key = '';
        foreach ($this->registry['directory'] ?? [] as $service) {
            if (($service['custom'] ?? false) && str_contains(strtolower((string) ($service['server'] ?? '')), 'openrouter.ai')) { $key = (string) ($service['api_key'] ?? ''); break; }
        }
        $management = $this->setting('openrouter_management_api_key');
        if ($management !== '') {
            $data = $this->http->request('GET', 'https://openrouter.ai/api/v1/credits', ['auth_bearer' => $management, 'timeout' => 15])->toArray()['data'] ?? [];
            $this->alerts->balance('openrouter', (float) ($data['total_credits'] ?? 0) - (float) ($data['total_usage'] ?? 0), 'USD', $this->threshold('openrouter'));
            return;
        }
        if ($key === '') { return; }
        $data = $this->http->request('GET', 'https://openrouter.ai/api/v1/key', ['auth_bearer' => $key, 'timeout' => 15])->toArray()['data'] ?? [];
        if (($data['limit_remaining'] ?? null) === null) {
            $this->alerts->unreadable('openrouter', 'This key has no limit: add an OpenRouter management key to read the account balance.');
            return;
        }
        $this->alerts->balance('openrouter', (float) $data['limit_remaining'], 'USD', $this->threshold('openrouter'));
    }

    private function elevenlabs(): void
    {
        if ((string) $this->elevenLabsKey === '') { return; }
        $data = $this->http->request('GET', 'https://api.elevenlabs.io/v1/user/subscription', ['headers' => ['xi-api-key' => $this->elevenLabsKey], 'timeout' => 15])->toArray();
        $this->alerts->balance('elevenlabs', (float) ($data['character_limit'] ?? 0) - (float) ($data['character_count'] ?? 0), 'characters', $this->threshold('elevenlabs'));
    }

    private function firecrawl(): void
    {
        if (trim((string) $this->firecrawlKey) === '') { return; }
        $data = $this->http->request('GET', 'https://api.firecrawl.dev/v1/team/credit-usage', ['auth_bearer' => trim((string) $this->firecrawlKey), 'timeout' => 15])->toArray()['data'] ?? [];
        $this->alerts->balance('firecrawl', (float) ($data['remaining_credits'] ?? $data['remainingCredits'] ?? 0), 'credits', $this->threshold('firecrawl'));
    }

    private function setting(string $name): string
    {
        return trim((string) (is_array($this->settings) ? ($this->settings[$name] ?? '') : ''));
    }

    private function threshold(string $provider): float
    {
        $value = $this->setting($provider . '_threshold');
        return is_numeric($value) && (float) $value >= 0 ? (float) $value : self::DEFAULT_THRESHOLDS[$provider];
    }
}
