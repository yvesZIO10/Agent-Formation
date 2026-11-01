<?php

declare(strict_types=1);

namespace Presentation\Services;

use Ai\Infrastructure\Services\CostCalculator;
use Option\Infrastructure\OptionResolver;
use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Les modèles qu'un Studio propose (Image ou Vidéo), tels que ses pages les reçoivent :
 * services configurés, modèles actifs de ce type, accordés ou non par le forfait, avec
 * leur estimation. Partagé par les pages des Studios et par le mode Studio du chat.
 */
final class StudioModels
{
    public function __construct(
        private ModelRegistry $registry,
        private OptionResolver $resolver,
        private CostCalculator $calc,
    ) {}

    /** @return list<array{key:string,name?:string,icon?:string,models:list<array>}> */
    public function services(WorkspaceEntity $workspace, string $type): array
    {
        // Sans abonnement : rien d'accordé. Un forfait sans liste (null) : tout est accordé.
        $subscription = $workspace->getSubscription();
        $granted = $subscription ? $subscription->getPlan()->getConfig()->models : [];
        // A plan that lists no music model but opens the Music studio grants them all, as the Studio's page does.
        $legacyMusic = $type === 'composition' && $granted !== null && $subscription?->getPlan()->getConfig()->composer->isEnabled;
        foreach ($legacyMusic ? $this->registry['directory'] : [] as $service) {
            foreach ($service['models'] as $model) {
                if ($model['type'] === 'composition' && isset($granted[$model['key']])) { $legacyMusic = false; }
            }
        }

        $services = [];
        foreach ($this->registry['directory'] as $service) {
            if (!$this->resolver->canResolve('option.' . $service['key'])) {
                continue;
            }

            $models = array_values(array_filter(
                $service['models'],
                fn($model) => $model['type'] === $type && ($model['enabled'] ?? false)
            ));

            foreach ($models as &$model) {
                $rates = $model['rates'] ?? $service['rates'] ?? [];
                unset($model['rates']);
                $model['granted'] = $granted === null || ($granted[$model['key']] ?? false) || $legacyMusic;
                // L'estimation d'une image se compte à la sortie, celle d'une vidéo à la prise, celle d'une musique
                // comme sur la page du Studio Musique (son multiplicateur).
                $model['estimation'] = match ($type) {
                    'image' => $this->calc->estimate($model['key'], CostCalculator::OUTPUT)->value,
                    'composition' => (float) ($model['multiplier'] ?? 0),
                    default => $this->calc->estimate($model['key'])->value,
                };
                if (($prices = $this->bySettings($model, $rates, $type)) !== null) { $model['estimations'] = $prices; }
            }
            unset($model);

            if ($models === []) {
                continue;
            }

            $service['models'] = $models;
            $services[] = array_intersect_key($service, array_flip(['key', 'name', 'icon', 'models']));
        }

        return $services;
    }

    /**
     * What a take costs for the settings that change its price (01/10), so the Studio's price follows
     * them: a video's length, and its quality; an image's settings that name a rate of the model (GPT
     * Image: its quality and its size), one image at a time -- the Studio counts the images. `by` names
     * the settings that make the key, `prices` maps « 720p|5 », « 5 » or « square_hd|high » to credits.
     * Null when nothing varies.
     *
     * @return null|array{by: list<string>, prices: array<string,float>}
     */
    private function bySettings(array $model, array $rates, string $type): ?array
    {
        if (!in_array($type, ['video', 'image'], true)) { return null; }
        $options = [];
        foreach ($model['config']['params'] ?? [] as $field) {
            $values = array_values(array_filter(array_map(fn ($option) => is_array($option) ? ($option['value'] ?? null) : $option, $field['options'] ?? []), 'is_scalar'));
            if ($values !== []) { $options[$field['key'] ?? ''] = $values; }
        }
        if ($type === 'video' && !isset($options['duration'])) { return null; }
        $tiers = array_values(array_intersect(CostCalculator::TIERED, array_keys($options)));
        if ($type === 'image') {
            // Only the settings the model is priced by: their values name a rate (« quality:high,auto+size:square_hd »).
            $priced = [];
            foreach ($rates as $rate) {
                foreach (preg_split('/[+,]/', strtolower((string) ($rate['type'] ?? ''))) as $name) { $priced[] = trim(substr($name, strpos($name, ':') === false ? 0 : strpos($name, ':') + 1)); }
            }
            $by = array_values(array_filter($tiers, fn ($key) => array_intersect(array_map(fn ($v) => strtolower((string) $v), $options[$key]), $priced) !== []));
        } else {
            $by = array_values(array_filter([$tiers[0] ?? null, 'duration']));
        }
        if ($by === []) { return null; }

        // Every combination of the settings in `by`, each also left unchosen ('' in the key, absent from
        // the request): picking a length while the resolution stays automatic priced nothing (02/10).
        $combinations = [[]];
        foreach ($by as $key) {
            $next = [];
            foreach ($combinations as $combination) {
                foreach (['', ...$options[$key]] as $value) { $next[] = $combination + [$key => (string) $value]; }
            }
            $combinations = $next;
        }
        $prices = [];
        foreach ($combinations as $chosen) {
            $params = array_filter($chosen, fn ($value) => $value !== '');
            $prices[implode('|', $chosen)] = (float) ($type === 'image'
                ? $this->calc->estimate($model['key'], CostCalculator::OUTPUT, $params + ['num_images' => 1, 'num_results' => 1, 'num_samples' => 1])
                : $this->calc->estimate($model['key'], params: $params))->value;
        }

        return ['by' => $by, 'prices' => $prices];
    }
}
