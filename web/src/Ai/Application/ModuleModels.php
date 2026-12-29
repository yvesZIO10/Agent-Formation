<?php

declare(strict_types=1);

namespace Ai\Application;

use Ai\Domain\Entities\AiModelEntity;
use Billing\Application\Services\CreditRates;

/**
 * The model behind each module that is not a chat, set in the back office (Modèles de l'IA): the tutorials filmed on a
 * workstation and the films. Nothing set, or a model switched off since: the newest Claude of its line.
 *
 * The films stay with Claude: their studio runs on its Agent SDK. The desktop agent speaks its language, translated
 * for the others (ScreenMessages).
 */
class ModuleModels
{
    public const CAPTURE = 'capture';
    public const GUARD = 'capture_guard';
    public const FILM_STANDARD = 'film_standard';
    public const FILM_ADVANCED = 'film_advanced';

    /** The line of Claude each module takes by itself, then those the back office may choose. */
    public const LINES = [
        self::CAPTURE => ['sonnet', 'opus', 'fable'],
        // Asked before each gesture: it must answer fast.
        self::GUARD => ['haiku', 'sonnet', 'opus'],
        self::FILM_STANDARD => ['sonnet', 'opus', 'fable'],
        self::FILM_ADVANCED => ['opus', 'sonnet', 'fable'],
    ];

    /** The lines of the others that were seen to find their way on a screen; none is offered before (28/12/2026). */
    private const ON_SCREEN = '/\A(gpt-[\d.]+-(astra|sol|terra|luna)|~?google\/gemini-neon-.+)\z/';

    public function __construct(private ChatModels $set, private AiModels $models, private CreditRates $rates)
    {
    }

    /** @return array{model:?string,provider:string,effort:?string} The effort is null when none is set, or not taken by this model. */
    public function of(string $module): array
    {
        [$key, $effort] = $this->set->of($module);
        $chosen = $key === null ? null : array_find(
            $this->models->all(),
            static fn(AiModelEntity $m): bool => $m->getModelKey() === $key && $m->isEnabled() && $m->canConverse() && self::fits($module, $m),
        );
        $model = $chosen ?? $this->models->claude(null, self::LINES[$module][0]);

        return [
            'model' => $model?->getModelKey(),
            'provider' => $model?->getProvider() ?? 'anthropic',
            'effort' => in_array($effort, $model?->getEfforts() ?? [], true) ? $effort : null,
        ];
    }

    public static function fits(string $module, AiModelEntity $model): bool
    {
        if ($model->getProvider() === 'anthropic') {
            return preg_match('/\Aclaude-(' . implode('|', self::LINES[$module]) . ')-/', $model->getModelKey()) === 1;
        }

        return in_array($module, [self::CAPTURE, self::GUARD], true)
            && in_array('image', (array) ($model->getFacts()['input'] ?? []), true)
            && preg_match(self::ON_SCREEN, $model->getModelKey()) === 1;
    }

    /**
     * What a million tokens of this model cost, in dollars, as the back office knows it. The others give no price for
     * their cache at times: it is then counted as read in full.
     *
     * @return array{input:float,output:float,cache_read:float,cache_write:float}|null Null: a price is missing.
     */
    public function prices(string $model, string $provider = 'anthropic'): ?array
    {
        $costs = array_column($this->rates->lines(), 'cost_usd', 'key');
        $prices = [];
        foreach (['input', 'output', 'cache_read', 'cache_write'] as $kind) {
            $cost = $costs["{$provider}/{$model}:{$kind}"] ?? ($provider === 'anthropic' || $kind === 'output' ? null : $prices['input'] ?? null);
            if ($cost === null) {
                return null;
            }
            $prices[$kind] = (float) $cost;
        }

        return $prices;
    }
}
