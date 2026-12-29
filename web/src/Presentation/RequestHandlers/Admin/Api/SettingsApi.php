<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Agent\Infrastructure\ClaudeRelay;
use Ai\Application\AiModels;
use Ai\Application\ModuleModels;
use Ai\Application\VideoVision\VideoVisionEngine;
use Assistant\Infrastructure\FileTexts;
use Billing\Infrastructure\Currency\RateProviderCollectionInterface;
use Billing\Infrastructure\Tax\TaxEngineInterface;
use Conversation\Infrastructure\LiveSessions;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Learning\Application\Certificates;
use Learning\Application\Reminders;
use Learning\Application\WebinarBroadcastService;
use Option\Application\OptionViewDataSanitizer;
use Option\Infrastructure\OptionResolver;
use Presentation\Resources\CurrencyResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\FileSystem\CdnAdapterCollectionInterface;
use Shared\Infrastructure\Helpers\LocaleAssetHelper;
use Shared\Infrastructure\I18n\LocaleSettings;
use Symfony\Component\Intl\Currencies;

/**
 * What the settings screens read: the options as the pages of Twig saw them
 * (every secret replaced by the sentinel, never in clear), and the lists their
 * selects offer.
 */
#[Route(path: '/settings', method: RequestMethod::GET)]
class SettingsApi extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private OptionResolver $options,
        private OptionViewDataSanitizer $sanitizer,
        private CdnAdapterCollectionInterface $cdnAdapters,
        private RateProviderCollectionInterface $rateProviders,
        private ServiceCollectionInterface $services,
        private LocaleSettings $localeSettings,
        private LocaleAssetHelper $localeAssets,
        #[Inject('config.dirs.webroot')]
        private string $webroot,
        private ?AiModels $aiModels = null,
        private ?VideoVisionEngine $videoVision = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $sanitized = $this->sanitizer->sanitize($this->options->getOptionMap());

        $currencies = array_keys(array_filter(
            Currencies::getNames(),
            fn($code) => CurrencyCode::tryFrom($code) !== null,
            ARRAY_FILTER_USE_KEY
        ));

        $named = function (iterable $items): array {
            $list = [];
            foreach ($items as $key => $item) {
                $list[] = ['key' => $key, 'name' => method_exists($item, 'getName') ? $item->getName() : $key];
            }
            return $list;
        };

        $manifest = $this->webroot . '/app.webmanifest';

        return new JsonResponse([
            'options' => $sanitized['option_map']['option'] ?? (object) [],
            'currencies' => array_map(fn($code) => new CurrencyResource($code), $currencies),
            'rate_providers' => $named($this->rateProviders),
            'tax_engines' => $named($this->services->ofType(TaxEngineInterface::class)),
            'cdn_adapters' => $named($this->cdnAdapters),
            'pwa' => json_decode(file_exists($manifest) ? (string) file_get_contents($manifest) : '{}'),
            // What applies when the admin field is left empty.
            'retention_version' => (string) env('PRIVACY_RETENTION_POLICY_VERSION', ''),
            'composio_env_configured' => trim((string) ($_ENV['COMPOSIO_API_KEY'] ?? getenv('COMPOSIO_API_KEY') ?: '')) !== '',
            'agent_env_target_version' => trim((string) ($_ENV['AGENT_TARGET_VERSION'] ?? getenv('AGENT_TARGET_VERSION') ?: '')),
            'languages' => $this->languages(),
            'language_default' => $this->localeSettings->default(),
            'language_source' => LocaleSettings::SOURCE,
            'ai_models' => $this->aiModelsList(),
            // What « le plus récent » is today, by line.
            'newest_claude' => array_map(fn(string $line): ?string => $this->aiModels?->claude(null, $line)?->getModelKey(), ['haiku' => 'haiku', 'sonnet' => 'sonnet', 'opus' => 'opus']),
            // Written in the code: shown, so that no model works unseen.
            'fixed_models' => [
                'transcription' => FileTexts::TRANSCRIPTION_MODEL,
                'dictation' => LiveSessions::DEFAULT_TRANSCRIPTION_MODEL,
                'webinar_voice' => WebinarBroadcastService::VOICE_MODEL,
                'webinar_rescue' => WebinarBroadcastService::RESCUE_MODEL,
            ],
            'ai_video_readers' => array_map(static fn($m): array => ['value' => $m->getModelKey(), 'label' => $m->getLabel()], $this->aiModels?->videoReaders() ?? []),
            'video_vision' => $this->videoVision?->config(),
            // The texts provided, shown in the default templates of the companies until the super-admin writes its own.
            'templates' => ['certificate' => Certificates::PROVIDED, 'reminders' => array_intersect_key(Reminders::provided(), Reminders::TEXTS)],
        ]);
    }

    /** @return list<array<string,mixed>> */
    private function languages(): array
    {
        $stats = $this->localeAssets->stats();
        $languages = [];
        foreach ($this->localeSettings->all() as $locale) {
            $figures = $stats[$locale['code']] ?? null;
            $languages[] = [
                ...$locale,
                // Null, not zero: nobody has measured it yet. Two decimals,
                // rounded down, so a language a few strings short never reads 100 %.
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

    /** @return list<array{value:string,label:string,provider:string,efforts:list<string>}> */
    private function aiModelsList(): array
    {
        if ($this->aiModels === null) {
            return [];
        }
        $out = [];
        foreach ($this->aiModels->all() as $model) {
            if ($model->isEnabled() && $model->canConverse()) {
                $out[] = [
                    'value' => $model->getModelKey(),
                    'label' => $model->getProvider() === 'anthropic'
                        ? $model->getLabel()
                        : $model->getLabel() . ' (' . ClaudeRelay::PROVIDERS[$model->getProvider()] . ')',
                    'provider' => $model->getProvider(),
                    'efforts' => $model->getEfforts(),
                    // The modules that do not take every model: those that take this one.
                    'modules' => array_values(array_filter(array_keys(ModuleModels::LINES), static fn(string $module): bool => ModuleModels::fits($module, $model))),
                ];
            }
        }

        return $out;
    }
}
