<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Providers;

use Application;
use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\ServiceProviderInterface;
use Shared\Infrastructure\I18n\Twig\GetTextExtension;
use Shared\Infrastructure\Twig\CustomExtension;
use Twig\Environment;
use Twig\Extra\Intl\IntlExtension;
use Twig\Extra\Markdown\DefaultMarkdown;
use Twig\Extra\Markdown\MarkdownExtension;
use Twig\Extra\Markdown\MarkdownRuntime;
use Twig\Loader\FilesystemLoader;
use Twig\RuntimeLoader\RuntimeLoaderInterface;

class ViewEngineProvider implements ServiceProviderInterface
{
    /**
     * @param string $viewsDir
     * @param string $cacheDir
     * @param bool $enableDebugging
     * @return void
     */
    public function __construct(
        private CustomExtension $customExtension,
        #[Inject('config.dirs.root')]
        private string $rootDir,
        #[Inject('config.dirs.views')]
        private string $viewsDir,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
        #[Inject('config.environment')]
        private string $environment = 'prod',
        #[Inject('config.enable_debugging')]
        private bool $enableDebugging = false,
        #[Inject('config.enable_caching')]
        private bool $enableCaching = false,
    ) {
    }

    /** @inheritDoc */
    public function register(Application $app): void
    {
        $loader = new FilesystemLoader();
        if (file_exists($this->viewsDir . '/overrides')) {
            $loader->addPath($this->viewsDir . '/overrides');
        }

        $loader->addPath($this->viewsDir);
        $loader->addPath($this->rootDir . '/resources/emails', 'emails');

        $twig = new Environment($loader, [
            // Disable caching in debug mode.
            'cache' => !$this->enableDebugging && $this->enableCaching ? $this->cacheDir : false,

            // Enable debugging in debug mode.
            'debug' => $this->enableDebugging,

            // Enable strict variables in debug mode.
            'strict_variables' => $this->enableDebugging,

            // Recompile a template whose source changed.
            //
            // Twig defaults this to `debug`, so an install running DEBUG=0 with
            // CACHE=true served whatever it compiled first and never noticed the
            // .twig files moving underneath it — for as long as nobody emptied
            // var/cache by hand, and there is no command that does. That is how a
            // page ended up running yesterday's markup against today's JS bundle,
            // calling a method the bundle no longer exported.
            //
            // Production keeps the pure-cache behaviour it has today: a deploy
            // ships a fresh tree, so the extra stat per template would buy
            // nothing there.
            'auto_reload' => $this->enableDebugging || $this->environment !== 'prod',
        ]);

        $twig->addExtension(new IntlExtension());
        $twig->addExtension(new GetTextExtension());
        $twig->addExtension(new MarkdownExtension());
        $twig->addExtension($this->customExtension);
        // Only what templates read: the whole $_ENV put the database password and JWT secret in every template (27/09).
        $twig->addGlobal('env', array_intersect_key($_ENV, ['HMR' => true, 'COOKIE_PREFIX' => true]));

        $twig->addRuntimeLoader(new class implements RuntimeLoaderInterface
        {
            public function load($class)
            {
                if (MarkdownRuntime::class === $class) {
                    return new MarkdownRuntime(new DefaultMarkdown());
                }

                return null;
            }
        });

        $app
            ->set(Environment::class, $twig)
            ->set(FilesystemLoader::class, $loader);
    }
}
