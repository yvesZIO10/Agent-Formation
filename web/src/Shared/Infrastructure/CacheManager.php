<?php

declare(strict_types=1);

namespace Shared\Infrastructure;

use Easy\Container\Attributes\Inject;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shared\Infrastructure\I18n\Catalog\BrowserCatalogBuilder;
use Throwable;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;

class CacheManager
{
    public function __construct(
        private CacheItemPoolInterface $cacheItemPool,
        private CacheInterface $cache,
        private BrowserCatalogBuilder $localeCatalogs,

        #[Inject('config.dirs.cache')]
        private string $cacheDir,
        private SafeFileRemover $files,

        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Clear everything derived from the installation's current state.
     *
     * The browser locale dictionaries belong here as much as the caches do:
     * they are generated from the `.po` catalogs, and installing, updating or
     * removing a plugin changes what those hold. Rebuilding them alongside the
     * cache means an operator who works entirely from the admin area never
     * ends up with translations that silently stop applying.
     */
    public function clearCache(): void
    {
        $this->cacheItemPool->clear();
        $this->cache->clear();
        $this->clearCacheDir();
        $this->rebuildLocaleCatalogs();
    }

    /**
     * A web root that cannot be written to is a reason to log and carry on,
     * not to fail the plugin install that asked for this.
     */
    private function rebuildLocaleCatalogs(): void
    {
        try {
            $this->localeCatalogs->build();
        } catch (Throwable $e) {
            $this->logger?->error(
                'Could not rebuild the browser locale catalogs: '
                    . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    private function clearCacheDir(): void
    {
        $this->files->clearDirectory($this->cacheDir, FileRemovalPurpose::CACHE, ['.gitkeep']);
    }
}
