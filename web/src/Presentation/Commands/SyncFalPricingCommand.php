<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Ai\Infrastructure\Services\CostCalculator;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Relève chez fal, pour chaque modèle vidéo du registre, l'unité facturée, son prix
 * et le prix moyen d'un appel (API « pricing » de fal), et les range dans
 * `fal_pricing`. CostCalculator s'en sert pour estimer un modèle jamais encore
 * facturé ici (23/09 : Kling lipsync réservé 15,4 crédits, facturé 154).
 * Ne touche ni aux tarifs en crédits ni à l'unité affichée par l'admin.
 *
 * À relancer après un déploiement ou un import de modèles.
 */
#[AsCommand(name: 'app:sync:fal-pricing')]
class SyncFalPricingCommand extends Command
{
    private const API = 'https://api.fal.ai/v1/models/pricing';

    public function __construct(
        private ModelRegistry $registry,
        private HttpClientInterface $http,
        private CostCalculator $calc,
        #[Inject('option.falai.api_key')]
        private ?string $apiKey = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Affiche sans enregistrer.');
        $this->addOption('credits-per-usd', null, InputOption::VALUE_REQUIRED, 'Règle de la plateforme, pour signaler les tarifs éloignés du prix fal.', '1100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->apiKey) { $output->writeln('<error>Aucune clé fal configurée.</error>'); return Command::FAILURE; }
        $headers = ['Authorization' => 'Key ' . $this->apiKey];
        $directory = $this->registry['directory'];

        $ids = [];
        foreach ($directory as $service) {
            if (($service['key'] ?? '') !== 'falai') { continue; }
            foreach ($service['models'] ?? [] as $model) {
                if (($model['type'] ?? '') === 'video') { $ids[] = self::endpoint($model); }
            }
        }

        $prices = [];
        $lookup = function (array $batch) use ($headers, &$prices): void {
            $response = $this->http->request('GET', self::API, ['headers' => $headers, 'query' => ['endpoint_id' => implode(',', $batch)]])->toArray();
            foreach ($response['prices'] ?? [] as $price) {
                if (($price['currency'] ?? '') === 'USD' && (float) ($price['unit_price'] ?? 0) > 0) { $prices[$price['endpoint_id']] = $price; }
            }
        };
        foreach (array_chunk(array_values(array_unique($ids)), 50) as $batch) {
            // fal refuse tout le lot pour un seul identifiant inconnu : on reprend alors un par un.
            try { $lookup($batch); }
            catch (\Throwable) { foreach ($batch as $id) { try { $lookup([$id]); } catch (\Throwable) {} } }
        }

        $synced = 0;
        $gaps = [];
        $perUsd = (float) $input->getOption('credits-per-usd');
        foreach ($directory as $s => $service) {
            if (($service['key'] ?? '') !== 'falai') { continue; }
            foreach ($service['models'] ?? [] as $m => $model) {
                $endpoint = self::endpoint($model);
                $price = $prices[$endpoint] ?? null;
                if ($price === null) { continue; }
                // Le prix moyen d'un appel chez fal, en unités : ce qu'un premier appel coûtera sans doute.
                // fal limite le débit de cette API (refus après une dizaine d'appels rapprochés) : on espace et on réessaie.
                $call = 0.0;
                foreach ([1, 3, 8] as $wait) {
                    sleep($wait);
                    try {
                        $call = (float) ($this->http->request('POST', self::API . '/estimate', ['headers' => $headers, 'json' => [
                            'estimate_type' => 'historical_api_price', 'endpoints' => [$endpoint => ['call_quantity' => 1]],
                        ]])->toArray()['total_cost'] ?? 0);
                        break;
                    } catch (\Throwable $error) {
                        if ($wait === 8) { $output->writeln('<comment>' . $endpoint . ' : ' . $error->getMessage() . '</comment>'); }
                    }
                }
                $pricing = ['unit' => (string) $price['unit'], 'unit_price' => (float) $price['unit_price'],
                    'call_units' => $call > 0 ? round($call / (float) $price['unit_price'], 3) : null, 'synced_at' => gmdate('c')];
                $directory[$s]['models'][$m]['fal_pricing'] = array_filter($pricing, fn ($v) => $v !== null);
                $output->writeln(sprintf('%-60s %-16s %8s $  appel ≈ %s unités', $model['key'], $pricing['unit'], $pricing['unit_price'], $pricing['call_units'] ?? '?'));
                $synced++;
                // Une facture = unités fal × tarif en crédits : un tarif loin du prix fal facture trop, ou à perte.
                $credits = (float) $this->calc->calculate(1, $model['key'])->value;
                $ratio = $perUsd > 0 && $credits > 0 ? $credits / ($pricing['unit_price'] * $perUsd) : null;
                if (($model['enabled'] ?? false) && $ratio !== null && ($ratio > 1.5 || $ratio < 0.9)) { $gaps[] = [$ratio, $model['key'], $credits, $pricing]; }
            }
        }

        $output->writeln(sprintf('%d modèles vidéo relevés sur %d.', $synced, count(array_unique($ids))));
        usort($gaps, fn ($a, $b) => $b[0] <=> $a[0]);
        foreach ($gaps as [$ratio, $key, $credits, $pricing]) {
            $output->writeln(sprintf('<comment>Tarif à revoir : %-55s %s crédits par « %s », prix fal %s $ (× %s = %s) : %s×</comment>',
                $key, $credits, $pricing['unit'], $pricing['unit_price'], $perUsd, round($pricing['unit_price'] * $perUsd, 3), round($ratio, 2)));
        }
        if ($input->getOption('dry-run')) { return Command::SUCCESS; }
        $this->registry['directory'] = $directory;
        $this->registry->save();

        return Command::SUCCESS;
    }

    /** L'identifiant fal du modèle : son point d'accès, la clé du registre n'étant parfois qu'un nom. */
    private static function endpoint(array $model): string
    {
        return trim((string) ($model['config']['endpoint'] ?? ''), '/') ?: (string) $model['key'];
    }
}
