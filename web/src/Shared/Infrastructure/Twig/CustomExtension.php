<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Twig;

use ReflectionClass;
use Shared\Infrastructure\Atributes\BuiltInAspect;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\Helpers\LocaleAssetHelper;
use Throwable;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\Extension\ExtensionInterface;
use Twig\TemplateWrapper;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

class CustomExtension extends AbstractExtension implements ExtensionInterface
{
    public function __construct(
        private AssetHelper $assetHelper,
        private LocaleAssetHelper $localeAssetHelper,
    ) {}

    public function getFunctions()
    {
        $funcs = [];

        // Allowed PHP functions
        $funcs[] = new TwigFunction('hash_hmac', 'hash_hmac');

        // Custom functions
        $funcs[] = new TwigFunction(
            'locale_script',
            $this->localeAssetHelper->getScriptUrl(...)
        );

        // Whether the workspace can start Agents: Routines live with the watches,
        // and the menu must not hide them when only the watch is closed (r06).
        // Resolved when a page asks, not with the extension: the console builds
        // the extension too, and can't build the Agents' profile (13/10).
        $funcs[] = new TwigFunction('agents_enabled', function (mixed $workspaceId): bool {
            if (!is_scalar($workspaceId) || (string) $workspaceId === '') { return false; }
            try {
                return \Application::make(\AgentWork\Infrastructure\RuntimeProfile::class)->enabled((string) $workspaceId);
            } catch (\Throwable) {
                return false;
            }
        });

        $funcs[] = new TwigFunction(
            'template',
            $this->template(...),
            ['needs_environment' => true]
        );

        return $funcs;
    }

    public function getFilters()
    {
        $filters = [];

        $filters[] = new TwigFilter(
            'asset', // asset_url is already used for the theme
            $this->assetHelper->getAssetUrl(...)
        );

        // Twig's |title capitalizes every word, an English headline habit: « Dossiers De Travail »,
        // « Modifier L’agent » in the browser tab. Titles keep the sentence's own case, first letter up.
        $filters[] = new TwigFilter('title', self::sentenceCase(...));

        return $filters;
    }

    public static function sentenceCase(?string $text): string
    {
        $text = (string) $text;

        return $text === '' ? '' : mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    public function getTests()
    {
        return [
            new TwigTest(
                'builtin',
                $this->isBuiltinAspect(...),
            ),
        ];
    }

    private function template(
        Environment $env,
        string $template,
        ?string $name = null,
        ?bool $strict = false
    ): TemplateWrapper {
        if ($strict) {
            return $env->createTemplate($template, $name);
        }

        try {
            $env->disableStrictVariables();
            $wrp = $env->createTemplate($template, $name);
            // $env->enableStrictVariables();

            return $wrp;
        } catch (Throwable $th) {
            return $env->createTemplate('{% verbatim %}' . $template . '{% endverbatim %}', $name);
        }
    }

    private function isBuiltinAspect($variable): bool
    {
        $rc = new ReflectionClass($variable);
        return count($rc->getAttributes(BuiltInAspect::class)) > 0;
    }
}
