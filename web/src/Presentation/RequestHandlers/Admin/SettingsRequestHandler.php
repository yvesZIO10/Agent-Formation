<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Billing\Infrastructure\Currency\RateProviderCollectionInterface;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Billing\Infrastructure\Tax\TaxEngineInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\CurrencyResource;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\Helpers\LocaleAssetHelper;
use Shared\Infrastructure\I18n\LocaleSettings;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Exception\MissingResourceException;

#[Route(path: '/settings', method: RequestMethod::GET)]
#[Route(
    path: '/settings/[general|logo|billing|payments|rate-providers|tax-engines|mail|smtp|policies|accounts|public-details|recaptcha|appearance|pwa|storage|cdn|claude|openrouter|languages:name]?',
    method: RequestMethod::GET
)]
#[Route(path: '/settings/[payments:group]/[paystack:name]', method: RequestMethod::GET)]
#[Route(
    path: '/settings/[identity-providers:group]/[google|linkedin|facebook|github:name]?',
    method: RequestMethod::GET
)]
#[Route(
    path: '/settings/[script-tags:group]/[google-analytics|google-tag-manager|intercom|custom:name]?',
    method: RequestMethod::GET
)]
class SettingsRequestHandler extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private PaymentGatewayFactoryInterface $factory,
        private CdnAdapterCollectionInterface $cdnAdapters,
        private RateProviderCollectionInterface $rateProviders,
        private ServiceCollectionInterface $serviceCollection,
        private LocaleSettings $localeSettings,
        private LocaleAssetHelper $localeAssets,
        #[Inject('config.dirs.webroot')]
        private string $webroot,
    ) {
    }

    /**
     * @throws MissingResourceException
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $name = $request->getAttribute('name') ?: 'index';
        $group = $request->getAttribute('group');

        if ($group) {
            $name = $group . '/' . $name;
        }

        $data = [];
        $currencies = array_filter(
            Currencies::getNames(),
            fn($code) => CurrencyCode::tryFrom($code) !== null,
            ARRAY_FILTER_USE_KEY
        );

        $data['currencies'] = array_map(
            fn($code) => new CurrencyResource($code),
            array_keys($currencies)
        );

        // What applies when an admin field is left empty (t03, lot 3).
        $data['server_settings'] = [
            'retention_version' => (string) env('PRIVACY_RETENTION_POLICY_VERSION', ''),
        ];

        $data['payment_gateways'] = $this->factory;
        $data['cdn_adapters'] = $this->cdnAdapters;
        $data['rate_providers'] = $this->rateProviders;
        $data['tax_engines'] = $this->serviceCollection
            ->ofType(TaxEngineInterface::class);

        $path = $this->webroot . '/app.webmanifest';
        $data['pwa'] = json_decode(
            file_exists($path) ? file_get_contents($path) : '{}'
        );

        if ($name === 'languages') {
            $data['languages'] = $this->languages();
            $data['language_default'] = $this->localeSettings->default();
            $data['language_source'] = LocaleSettings::SOURCE;
        }

        return new ViewResponse(
            '/templates/admin/settings/' . $name . '.twig',
            $data
        );
    }

    /**
     * The catalogue, each language carrying whether it is on and how much of
     * the interface it covers.
     *
     * `complete` is counted rather than derived from the percentage: the two
     * disagree for a language that is a few strings short.
     *
     * @return array<int,array<string,mixed>>
     */
    private function languages(): array
    {
        $stats = $this->localeAssets->stats();
        $languages = [];

        foreach ($this->localeSettings->all() as $locale) {
            $figures = $stats[$locale['code']] ?? null;

            $languages[] = [
                ...$locale,
                // Null, not zero: nobody has measured it yet, which is a
                // different thing from nothing being translated.
                // Two decimals, rounded down: three thousand strings mean a
                // whole percent is thirty of them, and rounding up would let a
                // language a few short of finished read as a hundred percent.
                'progress' => $figures && $figures['total'] > 0
                    ? floor(10000 * $figures['translated'] / $figures['total']) / 100
                    : null,
                'complete' => $figures
                    && $figures['total'] > 0
                    && $figures['translated'] >= $figures['total'],
            ];
        }

        return $languages;
    }
}
