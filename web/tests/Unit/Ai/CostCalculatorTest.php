<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\CostCalculator;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Services\ModelRegistry;

/**
 * Le tarif suit les réglages : un modèle à paliers (SD/HD, 4K) facture le
 * palier choisi, pas le plus élevé. Sans réglage, le tarif de base.
 */
final class CostCalculatorTest extends TestCase
{
    private function calc(array $rates, array $credit, string $key = 'seedance'): CostCalculator
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([
            ['key' => 'falai', 'models' => [['key' => $key, 'multiplier' => 10, 'rates' => $rates]]],
        ]);

        return new CostCalculator($registry, $credit);
    }

    public function testThePriceFollowsTheChosenResolution(): void
    {
        $calc = $this->calc(
            [['key' => 'seedance', 'type' => null], ['key' => 'seedance-4k', 'type' => '4k']],
            ['seedance' => 2, 'seedance-4k' => 8],
        );

        $this->assertEqualsWithDelta(80.0, $calc->calculate(10, 'seedance', params: ['resolution' => '4K'])->value, 0.0);
        $this->assertEqualsWithDelta(20.0, $calc->calculate(10, 'seedance', params: ['resolution' => '1080p'])->value, 0.0);
        $this->assertEqualsWithDelta(20.0, $calc->estimate('seedance')->value, 0.0, 'sans réglage : le tarif de base');
    }

    public function testGptImageIsPricedByItsQualityEvenBesideASize(): void
    {
        // 01/10 : fal facture GPT Image 2 selon la qualité (0,006 / 0,053 / 0,211 $ en 1024²) ; la taille, demandée à côté, ne nomme aucun palier.
        $calc = $this->calc(
            [['key' => 'gpt', 'type' => null], ['key' => 'gpt-low', 'type' => 'low'], ['key' => 'gpt-medium', 'type' => 'medium'], ['key' => 'gpt-high', 'type' => 'high']],
            ['gpt' => 242, 'gpt-low' => 7, 'gpt-medium' => 59, 'gpt-high' => 233],
            'gpt',
        );

        $this->assertEqualsWithDelta(14.0, $calc->calculate(2, 'gpt', params: ['size' => 'square_hd', 'quality' => 'low'])->value, 0.0);
        $this->assertEqualsWithDelta(233.0, $calc->calculate(1, 'gpt', params: ['size' => 'square_hd', 'quality' => 'high'])->value, 0.0);
        $this->assertEqualsWithDelta(242.0, $calc->calculate(1, 'gpt', params: ['size' => 'square_hd', 'quality' => 'auto'])->value, 0.0, '« Auto » : le tarif de base');
    }

    public function testAVideoIsPricedByWhatFalCountsItsSecondsOrItsTokens(): void
    {
        // 02/10 : fal compte les secondes de Kling et les jetons de Seedance (hauteur × largeur × secondes × 24 / 1024).
        // Un Seedance Fast de 4 s en 480p : 38,88 milliers de jetons, facturé 38,8 ; payé 10 324 crédits au tarif à la seconde.
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE library_item (discr TEXT, model TEXT, state INT, created_at TEXT, request_params TEXT, meta TEXT)');
        $db->insert('library_item', ['discr' => 'video', 'model' => 'seedance-fast', 'state' => 3, 'created_at' => '2026-09-20 12:12:31',
            'request_params' => json_encode(['duration' => '4', 'resolution' => '480p']), 'meta' => json_encode(['falai_billable_units' => 38.8])]);
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'kling', 'type' => 'video', 'multiplier' => 10, 'rates' => [['key' => 'kling', 'unit' => 'seconds']], 'fal_pricing' => ['unit' => 'seconds']],
            ['key' => 'seedance-fast', 'type' => 'video', 'multiplier' => 15, 'rates' => [['key' => 'seedance-fast', 'unit' => '1000 tokens']], 'fal_pricing' => ['unit' => '1000 tokens']],
        ]]]);
        $calc = new CostCalculator($registry, ['kling' => 92.4, 'seedance-fast' => 12.32], $db);

        $this->assertEqualsWithDelta(462.0, $calc->estimate('kling', params: ['duration' => '5'])->value, 0.01, '5 s, pas le forfait de 10');
        $this->assertEqualsWithDelta(38.88 * 12.32, $calc->estimate('seedance-fast', params: ['duration' => '4', 'resolution' => '480p'])->value, 0.01);
        $this->assertEqualsWithDelta(108 * 12.32, $calc->estimate('seedance-fast', params: ['duration' => '5'])->value, 0.01, '720p par défaut, pas la facture en 480p');
        $this->assertEqualsWithDelta(38.8 * 12.32, $calc->calculate(38.8, 'seedance-fast')->value, 0.01, 'la facture de fal au tarif des jetons');
    }

    public function testAFalSecondCountedAtTheLowestResolutionIsScaledByTheChosenOne(): void
    {
        // 12/10 : Wan 3.0, 4 unités pour 2 s en 720p ; non réglé, fal rend en 1080p.
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'wan', 'type' => 'video', 'multiplier' => 10, 'rates' => [['key' => 'wan', 'unit' => 'seconds']],
                'fal_pricing' => ['unit' => 'seconds'], 'fal_units_per_second' => ['480p' => 1, '720p' => 2, '1080p' => 4]],
        ]]]);
        $calc = new CostCalculator($registry, ['wan' => 55]);

        $this->assertEqualsWithDelta(4 * 55, $calc->estimate('wan', params: ['duration' => '2', 'resolution' => '720p'])->value, 0.01);
        $this->assertEqualsWithDelta(20 * 55, $calc->estimate('wan', params: ['duration' => '5'])->value, 0.01);
    }

    public function testKling4IsPricedPerFalSecondAtTheChosenResolution(): void
    {
        // 21/10 : fal compte une seconde en 720p (0,157 $) ; 1080p, 0,235 $, rendu par défaut ; la retouche
        // paie la source et la sortie, 0,094 $ ou 0,141 $ la seconde. Les fiches du catalogue, pas une copie.
        $catalogue = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'), true);
        $falai = array_values(array_filter($catalogue['directory'], fn ($service) => $service['key'] === 'falai'))[0];
        $cards = array_values(array_filter($falai['models'], fn ($model) => str_starts_with($model['key'], 'kling/v4') || $model['key'] === 'blackforestlabs/flux-3-max'));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => $cards]]);
        require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46780.php';
        $calc = new CostCalculator($registry, \Migrations\MySql\Version46780::RATES);

        $this->assertEqualsWithDelta(1.5 * 172.7 * 5, $calc->estimate('kling/v4', params: ['duration' => '5'])->value, 0.01, '1,5 unité la seconde : 0,2355 $');
        $this->assertEqualsWithDelta(0.157 * 1100 * 10, $calc->estimate('kling/v4', params: ['duration' => 10, 'resolution' => '720p'])->value, 0.01);
        $this->assertEqualsWithDelta(1.2 * 172.7 * 10, $calc->estimate('kling/v4/video-to-video/edit', params: ['input_seconds' => 10, 'resolution' => '720p'])->value, 0.01, '10 s de source, 10 de sortie : 1,88 $');
        $this->assertEqualsWithDelta(1.8 * 172.7 * 10, $calc->estimate('kling/v4/video-to-video/edit', params: ['input_seconds' => 10])->value, 0.01, '1080p par défaut : 2,82 $');
        $this->assertEqualsWithDelta(3 * 172.7, $calc->calculate(3, 'kling/v4/video-to-video/edit')->value, 0.01, 'la facture : unités fal × tarif');
        // FLUX 3 Max, mesuré le 21/10 : 10 unités pour 5 s en 720p (défaut), 17,06 en 1080p.
        $this->assertEqualsWithDelta(10 * 93.5, $calc->estimate('blackforestlabs/flux-3-max', params: ['duration' => 5])->value, 0.01);
        $this->assertEqualsWithDelta(17.059 * 93.5, $calc->estimate('blackforestlabs/flux-3-max', params: ['duration' => 5, 'resolution' => '1080p'])->value, 1);
    }

    public function testFluxVideoUpscaleReservesItsDearestSecondAndBillsWhatFalCounts(): void
    {
        // 23/10 : 0,045 $ l'unité ; la seconde de sortie vaut 1,9 à 10,5 unités selon la définition
        // rendue, inconnue avant le rendu : la réservation prend la plus chère (4K créatif, 0,474 $).
        $catalogue = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/config/registry/base.json'), true);
        $falai = array_values(array_filter($catalogue['directory'], fn ($service) => $service['key'] === 'falai'))[0];
        $cards = array_values(array_filter($falai['models'], fn ($model) => $model['key'] === 'blackforestlabs/flux-video-upscale'));
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => $cards]]);
        require_once dirname(__DIR__, 3) . '/migrations/mysql/Version46790.php';
        $calc = new CostCalculator($registry, \Migrations\MySql\Version46790::RATES);

        $this->assertEqualsWithDelta(0.474 * 1100 * 10, $calc->estimate('blackforestlabs/flux-video-upscale', params: ['input_seconds' => 10])->value, 1);
        $this->assertEqualsWithDelta(18.67 * 49.5, $calc->calculate(18.67, 'blackforestlabs/flux-video-upscale')->value, 0.01, 'la facture : 10 s en 1080p fidèle, 0,84 $');
    }

    public function testIdeogramIsPricedByItsSpeedAndUnsetIsWhatFalRendersByDefault(): void
    {
        // 01/10 : mesuré chez fal, Turbo 0,75 unité à 0,01 $, Balanced 1,5, Quality 2,5 ; Balanced par défaut.
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [[
            'key' => 'ideogram', 'type' => 'image', 'config' => ['params' => [['key' => 'rendering_speed', 'default' => 'BALANCED', 'options' => [['value' => 'TURBO'], ['value' => 'BALANCED'], ['value' => 'QUALITY']]]]],
            'rates' => [['key' => 'ideogram', 'type' => null, 'unit' => 'image'], ['key' => 'ideogram-turbo', 'type' => 'rendering_speed:turbo', 'unit' => 'image', 'default' => 8.25],
                ['key' => 'ideogram-balanced', 'type' => 'rendering_speed:balanced', 'unit' => 'image', 'default' => 16.5], ['key' => 'ideogram-quality', 'type' => 'rendering_speed:quality', 'unit' => 'image', 'default' => 27.5]],
        ]]]]);
        $calc = new CostCalculator($registry, ['ideogram' => 8.25]);

        $this->assertEqualsWithDelta(27.5, $calc->calculate(1, 'ideogram', params: ['rendering_speed' => 'QUALITY'])->value, 0.0001);
        $this->assertEqualsWithDelta(8.25, $calc->calculate(1, 'ideogram', params: ['rendering_speed' => 'TURBO'])->value, 0.0001);
        $this->assertEqualsWithDelta(33.0, $calc->calculate(2, 'ideogram', params: [])->value, 0.0001, 'rien de choisi : ce que fal rend par défaut');
        $this->assertSame('image', $calc->unitOf('ideogram'));
    }

    public function testGptImageIsPricedByItsSizeAndQualityWithTheCataloguesDefault(): void
    {
        // 01/10 : mesuré chez fal en basse qualité, 0,006 $ en 1:1 HD et 0,003 $ en 16:9 ; le plus précis l'emporte.
        $calc = $this->calc([
            ['key' => 'gpt', 'type' => null],
            ['key' => 'gpt-high', 'type' => 'high', 'default' => 233],
            ['key' => 'gpt-high-16x9', 'type' => 'quality:high,auto+size:portrait_16_9,landscape_16_9', 'default' => 117],
            ['key' => 'gpt-low-16x9', 'type' => 'quality:low+size:portrait_16_9,landscape_16_9', 'default' => 4],
            ['key' => 'gpt-auto-size', 'type' => 'quality:high,auto+size:auto', 'default' => 271],
            ['key' => 'gpt-high-square', 'type' => 'quality:high,auto+size:square', 'default' => 202],
            ['key' => 'gpt-any', 'type' => '4k,2160p', 'default' => 500],
        ], ['gpt' => 242, 'gpt-low-16x9' => 5], 'gpt');

        $this->assertEqualsWithDelta(117.0, $calc->calculate(1, 'gpt', params: ['size' => 'landscape_16_9', 'quality' => 'high'])->value, 0.0, 'taille et qualité');
        $this->assertEqualsWithDelta(117.0, $calc->calculate(1, 'gpt', params: ['size' => 'portrait_16_9', 'quality' => 'auto'])->value, 0.0, '« Auto » : comme la haute');
        $this->assertEqualsWithDelta(233.0, $calc->calculate(1, 'gpt', params: ['size' => 'square_hd', 'quality' => 'high'])->value, 0.0, 'sans tarif pour cette taille : celui de la qualité');
        $this->assertEqualsWithDelta(5.0, $calc->calculate(1, 'gpt', params: ['size' => 'landscape_16_9', 'quality' => 'low'])->value, 0.0, 'la valeur de l’admin passe avant celle du catalogue');
        $this->assertEqualsWithDelta(202.0, $calc->calculate(1, 'gpt', params: ['size' => 'square', 'quality' => 'auto'])->value, 0.0, '« auto » de la qualité ne vaut pas la taille « auto »');
        $this->assertEqualsWithDelta(500.0, $calc->calculate(1, 'gpt', params: ['resolution' => '2160p'])->value, 0.0, 'un type à plusieurs valeurs : l’une ou l’autre');
    }

    public function testAVideoIsEstimatedFromItsDurationAndTheLatestInvoices(): void
    {
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE library_item (discr TEXT, model TEXT, state INT, created_at TEXT, request_params TEXT, meta TEXT)');
        $bill = fn (string $model, array $params, float $units, int $state = 3) => $db->insert('library_item', ['discr' => 'video', 'model' => $model,
            'state' => $state, 'created_at' => '2026-09-22 10:00:00', 'request_params' => json_encode($params), 'meta' => json_encode(['falai_billable_units' => $units])]);
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'kling', 'type' => 'video', 'multiplier' => 8, 'rates' => [['key' => 'kling', 'unit' => 'seconds']]],
            ['key' => 'seedance', 'type' => 'video', 'multiplier' => 15, 'rates' => [['key' => 'seedance', 'unit' => 'seconds']]],
        ]]]);
        $calc = fn () => new CostCalculator($registry, ['kling' => 1, 'seedance' => 1], $db);

        // Sans facture : jamais moins que le forfait, ni qu'une unité par seconde.
        self::assertEqualsWithDelta(8.0, $calc()->estimate('kling', params: ['duration' => '5'])->value, 0.0001);
        self::assertEqualsWithDelta(10.0, $calc()->estimate('kling', params: ['duration' => '10'])->value, 0.0001);
        self::assertEqualsWithDelta(8.0, $calc()->estimate('kling', params: ['duration' => 'auto'])->value, 0.0001, '« auto » : le forfait');

        // Kling facturé à la seconde : 5 s = 5 unités, donc 10 s = 10.
        $bill('kling', ['duration' => '5'], 5.0);
        $bill('kling', ['duration' => '3'], 9.0, 4); // une vidéo échouée ne compte pas
        self::assertEqualsWithDelta(10.0, $calc()->estimate('kling', params: ['duration' => '10'])->value, 0.0001);

        // Seedance facturé en jetons vidéo, selon la résolution : 4 s en 480p = 38,8 unités.
        $bill('seedance', ['duration' => '4', 'resolution' => '480p'], 38.8);
        $bill('seedance', ['duration' => '4', 'resolution' => '1080p'], 194.4);
        self::assertEqualsWithDelta(77.6, $calc()->estimate('seedance', params: ['duration' => '8s', 'resolution' => '480p'])->value, 0.0001);
        self::assertEqualsWithDelta(243.0, $calc()->estimate('seedance', params: ['duration' => 5, 'resolution' => '1080p'])->value, 0.0001);
        // Un palier jamais facturé reprend le plus haut connu.
        self::assertEqualsWithDelta(243.0, $calc()->estimate('seedance', params: ['duration' => 5, 'resolution' => '720p'])->value, 0.0001);
    }

    public function testAnAutoDurationIsHeldAtTheLongestTheModelOffersNotAtFalsAverageCall(): void
    {
        // 01/10 : Seedance 2.0 sans durée affichait 108 441 crédits (324,9 unités, l'appel moyen chez fal) ; 15 s en valent 5 006.
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE library_item (discr TEXT, model TEXT, state INT, created_at TEXT, request_params TEXT, meta TEXT)');
        $durations = ['key' => 'duration', 'options' => [['value' => 'auto'], ['value' => '4'], ['value' => '15'], ['value' => '8']]];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'seedance', 'type' => 'video', 'multiplier' => 15, 'rates' => [['key' => 'seedance', 'unit' => 'seconds']],
                'fal_pricing' => ['call_units' => 324.9], 'config' => ['params' => [$durations]]],
        ]]]);
        $calc = new CostCalculator($registry, ['seedance' => 333.74], $db);

        self::assertEqualsWithDelta(5006.1, $calc->estimate('seedance')->value, 0.0001);
        self::assertEqualsWithDelta(5006.1, $calc->estimate('seedance', params: ['duration' => 'auto'])->value, 0.0001);
    }

    public function testAVideoWithoutADurationIsEstimatedFromWhatItsGenerationsCost(): void
    {
        // 23/09 : Kling lipsync réservé 1 unité (15,4 crédits), facturé 10 par fal (154).
        // Sans durée à demander, le prix suit le média fourni : les factures disent ce que coûte une génération.
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE library_item (discr TEXT, model TEXT, state INT, created_at TEXT, request_params TEXT, meta TEXT)');
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            ['key' => 'lipsync', 'type' => 'video', 'multiplier' => 1, 'rates' => [['key' => 'lipsync', 'unit' => 'video']]],
        ]]]);
        $calc = fn () => new CostCalculator($registry, ['lipsync' => 15.4], $db);

        self::assertEqualsWithDelta(15.4, $calc()->estimate('lipsync')->value, 0.0001, 'sans facture : le forfait');
        $db->insert('library_item', ['discr' => 'video', 'model' => 'lipsync', 'state' => 6, 'created_at' => '2026-09-23 13:05:00', 'request_params' => '{}', 'meta' => json_encode(['falai_billable_units' => 10])]);
        self::assertEqualsWithDelta(154.0, $calc()->estimate('lipsync')->value, 0.0001);

        // Avec la durée de la vidéo fournie (MediaDuration), la facture donne le prix d'une seconde :
        // 10 unités pour 5 s, donc un clip de 12 s en vaut 24.
        $db->insert('library_item', ['discr' => 'video', 'model' => 'lipsync', 'state' => 3, 'created_at' => '2026-09-23 13:30:00', 'request_params' => '{}', 'meta' => json_encode(['falai_billable_units' => 10, 'input_seconds' => 5.0])]);
        self::assertEqualsWithDelta(24 * 15.4, $calc()->estimate('lipsync', params: ['input_seconds' => 12.0])->value, 0.0001);
        // Un clip court ne descend pas sous le forfait.
        self::assertEqualsWithDelta(15.4, $calc()->estimate('lipsync', params: ['input_seconds' => 0.4])->value, 0.0001);
    }

    public function testAModelNeverBilledHereIsHeldAtWhatFalPublishes(): void
    {
        // Avant toute facture : l'unité publiée par fal (app:sync:fal-pricing) fait le calcul,
        // et pour une unité opaque, le prix moyen d'un appel chez fal (Kling lipsync : 0,21 $ = 15 unités).
        $db = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE library_item (discr TEXT, model TEXT, state INT, created_at TEXT, request_params TEXT, meta TEXT)');
        $model = fn (string $key, string $unit, array $fal) => ['key' => $key, 'type' => 'video', 'multiplier' => 1, 'rates' => [['key' => $key, 'unit' => $unit]], 'fal_pricing' => $fal];
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([['key' => 'falai', 'models' => [
            $model('upscale', 'video', ['unit' => 'seconds', 'unit_price' => 0.01]),
            $model('sfx', 'video', ['unit' => '5 seconds', 'unit_price' => 0.1]),
            $model('sync', 'video', ['unit' => 'minutes', 'unit_price' => 3]),
            $model('lipsync', 'video', ['unit' => 'units', 'unit_price' => 0.014, 'call_units' => 15]),
            $model('clip', 'seconds', []),
        ]]]);
        $calc = new CostCalculator($registry, ['upscale' => 11, 'sfx' => 110, 'sync' => 3300, 'lipsync' => 15.4, 'clip' => 10], $db);

        self::assertEqualsWithDelta(12 * 11, $calc->estimate('upscale', params: ['input_seconds' => 12.0])->value, 0.0001, '12 s à la seconde');
        self::assertEqualsWithDelta(3 * 110, $calc->estimate('sfx', params: ['input_seconds' => 12.0])->value, 0.0001, '12 s = 3 tranches de 5 s');
        self::assertEqualsWithDelta(1.5 * 3300, $calc->estimate('sync', params: ['input_seconds' => 90.0])->value, 0.0001, '90 s = une minute et demie');
        self::assertEqualsWithDelta(3300, $calc->estimate('sync', params: ['input_seconds' => 30.0])->value, 0.0001, 'jamais sous le forfait du registre');
        self::assertEqualsWithDelta(15 * 15.4, $calc->estimate('lipsync', params: ['input_seconds' => 5.0])->value, 0.0001, 'unité opaque : un appel moyen');
        self::assertEqualsWithDelta(15 * 15.4, $calc->estimate('lipsync')->value, 0.0001);
        // Une durée demandée suit la même unité ; sans relevé fal, celle du registre.
        self::assertEqualsWithDelta(3 * 110, $calc->estimate('sfx', params: ['duration' => '11'])->value, 0.0001);
        self::assertEqualsWithDelta(8 * 10, $calc->estimate('clip', params: ['duration' => '8'])->value, 0.0001);
        // Une facture d'ici l'emporte sur la moyenne de fal.
        $db->insert('library_item', ['discr' => 'video', 'model' => 'lipsync', 'state' => 3, 'created_at' => '2026-09-23 13:05:00', 'request_params' => '{}', 'meta' => json_encode(['falai_billable_units' => 10])]);
        self::assertEqualsWithDelta(154.0, (new CostCalculator($registry, ['lipsync' => 15.4], $db))->estimate('lipsync')->value, 0.0001);
    }

    public function testAChatModelIsHeldForATypicalAnswerNotForOneToken(): void
    {
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')->willReturn([
            ['key' => 'openai', 'models' => [[
                'key' => 'chat-llm',
                'type' => 'llm',
                'rates' => [
                    ['key' => 'chat-llm-input', 'type' => 'input'],
                    ['key' => 'chat-llm-output', 'type' => 'output'],
                ],
            ]]],
        ]);
        $calc = new CostCalculator($registry, ['chat-llm-input' => 1, 'chat-llm-output' => 3]);

        // 1 token × output rate was the whole reservation before: 3 credits of
        // hold against answers that cost hundreds. A typical answer is held now.
        $this->assertEqualsWithDelta(
            CostCalculator::ESTIMATED_LLM_OUTPUT_TOKENS * 3,
            $calc->estimate('chat-llm')->value,
            0.0,
        );
        $this->assertEqualsWithDelta(1.0, $calc->calculate(1, 'chat-llm', CostCalculator::INPUT)->value, 0.0);

        // A run that died mid-stream is billed at least for the text already
        // sent: 1000 characters ≈ 250 tokens at the output rate. Nothing
        // streamed, nothing billed.
        $this->assertEqualsWithDelta(750.0, $calc->estimateStreamedOutput('chat-llm', 1000)->value, 0.0);
        $this->assertEqualsWithDelta(0.0, $calc->estimateStreamedOutput('chat-llm', 0)->value, 0.0);
        $this->assertEqualsWithDelta(13144.0, $calc->estimateChat('chat-llm', 3000)->value, 0.0);
        $this->assertGreaterThan(
            $calc->estimateChat('chat-llm', 3000)->value,
            $calc->estimateChat('chat-llm', 3000, 3)->value,
            'Repeated tool context must be included in the reservation.',
        );
    }

    public function testTieredModelsNoLongerBillEveryoneAtTheTopRate(): void
    {
        $calc = $this->calc(
            [['key' => 'sora-sd', 'type' => '720x1280, 1280x720'], ['key' => 'sora-hd', 'type' => '1024x1792, 1792x1024']],
            ['sora-sd' => 1, 'sora-hd' => 3],
        );

        $this->assertEqualsWithDelta(5.0, $calc->calculate(5, 'seedance', params: ['size' => '1280x720'])->value, 0.0);
        $this->assertEqualsWithDelta(15.0, $calc->calculate(5, 'seedance', params: ['size' => '1792x1024'])->value, 0.0);
        $this->assertEqualsWithDelta(15.0, $calc->calculate(5, 'seedance')->value, 0.0, 'aucun tarif de base : le plus élevé, comme avant');
    }

    /**
     * Lot E — l'écran d'un Studio estime ses cent modèles, et chaque
     * estimation reparcourait les six cents entrées du catalogue. Le
     * catalogue est lu une fois ; il se relit si le registre change.
     */
    public function testTheCatalogueIsReadOnceButNeverStale(): void
    {
        $premier = [['key' => 'falai', 'models' => [['key' => 'seedance', 'multiplier' => 10, 'rates' => [['key' => 'seedance']]]]]];
        $second = [['key' => 'falai', 'models' => [['key' => 'seedance', 'multiplier' => 2, 'rates' => [['key' => 'seedance']]]]]];

        $revision = 1;
        $reads = 0;
        $registry = $this->createMock(ModelRegistry::class);
        $registry->method('offsetGet')->with('directory')
            ->willReturnCallback(function () use (&$revision, &$reads, $premier, $second) { $reads++; return $revision === 1 ? $premier : $second; });
        $registry->method('revision')->willReturnCallback(function () use (&$revision) { return $revision; });

        $calc = new CostCalculator($registry, ['seedance' => 3]);

        // Deux estimations, une seule lecture du catalogue.
        self::assertEqualsWithDelta(30.0, $calc->estimate('seedance')->value, 0.0);
        self::assertEqualsWithDelta(30.0, $calc->estimate('seedance')->value, 0.0);
        self::assertSame(1, $reads);

        // Le registre a changé : l'index se refait.
        $revision = 2;
        self::assertEqualsWithDelta(6.0, $calc->estimate('seedance')->value, 0.0);
    }
}
