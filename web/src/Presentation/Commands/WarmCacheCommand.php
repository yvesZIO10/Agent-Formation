<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\EventDispatcher\Mapper\ListenerAttributeMapper;
use Easy\Router\Mapper\AttributeMapper;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionObject;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Shared\Infrastructure\CacheManager;
use SplFileInfo;
use stdClass;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Twig\Environment;

#[AsCommand(name: 'app:cache:warm')]
final class WarmCacheCommand extends Command
{
    public function __construct(
        private CacheManager $cache,
        private CacheItemPoolInterface $cachePool,
        private AttributeMapper $routes,
        private ListenerAttributeMapper $listeners,
        private EntityManagerInterface $entityManager,
        private Environment $twig,
        #[Inject('config.dirs.views')]
        private string $viewsDir,
        #[Inject('config.dirs.cache')]
        private string $cacheDir,
        #[Inject('config.enable_caching')]
        private bool $cachingEnabled = false,
        #[Inject('config.enable_debugging')]
        private bool $debuggingEnabled = false,
        #[Inject('config.environment')]
        private string $environment = 'install',
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'clear',
            null,
            InputOption::VALUE_NONE,
            'Clear existing application caches before warming them.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (
            strtolower($this->environment) === 'prod'
            && (!$this->cachingEnabled || $this->debuggingEnabled)
        ) {
            throw new RuntimeException(
                'Cache warming requires CACHE=true and DEBUG=false.',
            );
        }

        if ($input->getOption('clear')) {
            $this->cache->clearCache();
        } else {
            // Warming must rebuild source-derived registries. Reusing these
            // entries leaves newly added HTTP routes and event subscribers
            // invisible until an operator discovers and runs --clear.
            $this->cachePool->deleteItem('routes');
            $this->cachePool->deleteItem('subscribers');
        }

        $this->routes->enableCaching();
        $routeCount = iterator_count($this->routes->getIterator());
        $subscriberCount = $this->warmSubscribers();

        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $proxyableMetadata = array_values(array_filter(
            $metadata,
            static fn ($mapping): bool => !$mapping->getReflectionClass()->isFinal(),
        ));
        $this->entityManager->getProxyFactory()->generateProxyClasses(
            $proxyableMetadata,
            $this->cacheDir,
        );

        $templateCount = $this->warmTwigTemplates();

        $output->writeln(sprintf(
            'Cache warmed: %d routes, %d subscribers, %d Doctrine mappings, %d Twig templates.',
            $routeCount,
            $subscriberCount,
            count($metadata),
            $templateCount,
        ));

        return Command::SUCCESS;
    }

    private function warmSubscribers(): int
    {
        $this->listeners->enableCaching();
        iterator_to_array($this->listeners->getListenersForEvent(new stdClass()));

        $reflection = new ReflectionObject($this->listeners);
        $property = $reflection->getProperty('subscribers');
        $subscribers = $property->getValue($this->listeners);
        $subscribers = is_array($subscribers) ? $subscribers : [];

        $item = $this->cachePool->getItem('subscribers');
        $item->set($subscribers);
        $this->cachePool->save($item);

        return count($subscribers);
    }

    private function warmTwigTemplates(): int
    {
        $count = 0;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(
                $this->viewsDir,
                RecursiveDirectoryIterator::SKIP_DOTS,
            ),
        );

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'twig') {
                continue;
            }

            $relative = str_replace('\\', '/', substr(
                $file->getPathname(),
                strlen(rtrim($this->viewsDir, '/\\')) + 1,
            ));
            $this->twig->load($relative);
            $count++;
        }

        return $count;
    }
}
