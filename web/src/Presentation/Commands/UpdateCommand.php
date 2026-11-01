<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Easy\Container\Attributes\Inject;
use Plugin\Domain\PluginWrapper;
use Plugin\Domain\Repositories\PluginRepositoryInterface;
use Plugin\Infrastructure\Helpers\ComposerHelper;
use Psr\Container\ContainerInterface;
use Ramsey\Uuid\Nonstandard\Uuid;
use RuntimeException;
use Shared\Infrastructure\CacheManager;
use Shared\Infrastructure\I18n\Catalog\CatalogRepository;
use Shared\Infrastructure\FileSystem\FileSystemInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use ZipArchive;

#[AsCommand(name: 'app:update')]
class UpdateCommand extends Command
{
    public function __construct(
        private ContainerInterface $container,
        private PluginRepositoryInterface $repo,
        private ComposerHelper $helper,
        private CacheManager $cache,
        private FileSystemInterface $fs,
        private CatalogRepository $catalogs,
        private DependencyFactory $df,

        #[Inject('config.dirs.root')]
        private string $rootDir,

        #[Inject('config.dirs.webroot')]
        private string $webroot
    ) {
        parent::__construct();
        set_time_limit(0);
    }

    protected function configure(): void
    {
        $this->addArgument(
            'file',
            InputArgument::REQUIRED,
            'Path to the update file'
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $file =  $input->getArgument('file');

        $zip = new ZipArchive;
        if ($zip->open($file) !== true) {
            throw new InvalidArgumentException('Could not open file');
        }

        $backupDir = '/var/update/' . Uuid::uuid4()->toString();

        // Take backup for folowing files and folders
        $paths = ['locale', 'LICENSE', 'data/domains.txt'];
        foreach ($paths as $path) {
            if ($this->fs->fileExists($path)) {
                $this->fs->copy('/' . $path, $backupDir . '/' . $path);
                continue;
            }

            if ($this->fs->directoryExists($path)) {
                $files = $this->fs->listContents($path, true);

                foreach ($files as $f) {
                    if ($f->isDir()) {
                        continue;
                    }

                    $this->fs->copy($f->path(), $backupDir . '/' . $f->path());
                }
            }
        }

        // Extract files
        $zip->extractTo($this->rootDir);
        $zip->close();

        // Migrate DB
        $in = new ArrayInput([]);
        $in->setInteractive(false);

        $cmd = new MigrateCommand($this->df);
        $cmd->run($in, $output);

        // Reinstall plugins
        $packages = [];
        /** @var PluginWrapper */
        foreach ($this->repo as $pw) {
            $packages[] = $pw->context->name->value;
        }
        $this->helper->require($packages, $output);

        // Move back backup files
        foreach ($paths as $path) {
            if ($this->fs->fileExists($backupDir . '/' . $path)) {
                $this->fs->copy($backupDir . '/' . $path, $path);
                $this->fs->delete($backupDir . '/' . $path);
                continue;
            }

            if ($this->fs->directoryExists($backupDir . '/' . $path)) {
                $files = $this->fs->listContents($backupDir . '/' . $path, true);

                foreach ($files as $f) {
                    if ($f->isDir()) {
                        continue;
                    }

                    $target = substr($f->path(), strlen($backupDir));

                    if (str_ends_with($target, '.po')) {
                        $this->restoreCatalog($f->path(), $target);
                        continue;
                    }

                    if (basename($target) === 'locale.json') {
                        $this->restoreCatalogue($f->path(), $target);
                        continue;
                    }

                    $this->fs->copy($f->path(), $target);
                }

                $this->fs->deleteDirectory($backupDir . '/' . $path);
            }
        }

        // Remove backup directory
        $this->fs->deleteDirectory($backupDir);

        // Extract locales
        /** @var ExtractLocaleMessagesCommand */
        $cmd = $this->container->get(ExtractLocaleMessagesCommand::class);

        // An update runs from the admin area as often as from a terminal, and
        // there is nobody there to answer a prompt.
        $in = new ArrayInput([]);
        $in->setInteractive(false);

        $cmd->run($in, $output);

        // Synchronize default public directory contents with custom public 
        // directory if configured
        if (basename($this->webroot) !== 'public') {
            $files = $this->fs->listContents('/public/', true);

            foreach ($files as $f) {
                if ($f->isDir()) {
                    continue;
                }

                $this->fs->copy(
                    $f->path(),
                    "/" . basename($this->webroot) . '/' . substr($f->path(), strlen('/public'))
                );
            }
        }

        // Clear cache
        $this->cache->clearCache();

        return Command::SUCCESS;
    }

    /**
     * Merge the language catalogue rather than replacing it either way.
     *
     * The release decides which languages exist — copying the old file back
     * whole means a language added by an update never appears. The
     * installation decides which are switched on, and on an install that has
     * never opened the admin page that choice lives nowhere else, so taking the
     * release's flags would quietly switch languages off.
     */
    private function restoreCatalogue(string $backup, string $target): void
    {
        try {
            $installed = json_decode($this->fs->read($backup), true);

            if (!$this->fs->fileExists($target)) {
                $this->fs->copy($backup, $target);

                return;
            }

            $release = json_decode($this->fs->read($target), true);

            if (!is_array($release) || !is_array($installed)) {
                throw new RuntimeException('Unreadable locale catalogue.');
            }

            $chosen = [];

            foreach ($installed['locales'] ?? [] as $locale) {
                if (isset($locale['code'])) {
                    $chosen[$locale['code']] = $locale;
                }
            }

            $locales = [];

            foreach ($release['locales'] ?? [] as $locale) {
                $code = $locale['code'] ?? null;
                $locales[] = $code !== null && isset($chosen[$code])
                    ? [...$locale, 'enabled' => $chosen[$code]['enabled'] ?? false]
                    : $locale;

                unset($chosen[$code]);
            }

            // Anything the installation has that the release does not, such as
            // a language somebody added by hand, stays.
            $release['locales'] = [...$locales, ...array_values($chosen)];
            $release['default'] = $installed['default'] ?? $release['default'] ?? 'en-US';

            $this->fs->write(
                $target,
                json_encode($release, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            );
        } catch (Throwable) {
            $this->fs->copy($backup, $target);
        }
    }

    /**
     * Put this installation's translations back, without losing the release's.
     *
     * Copying the old catalog over the new one keeps the operator's edits but
     * discards every translation the release added, so strings introduced by
     * the update would show up in English until somebody ran the translator by
     * hand. Merging keeps both: the release's catalog is the base, and this
     * installation's own translations win wherever it has them.
     */
    private function restoreCatalog(string $backup, string $target): void
    {
        try {
            $operator = $this->catalogs->parse($this->fs->read($backup));

            if ($this->fs->fileExists($target)) {
                $release = $this->catalogs->parse($this->fs->read($target));
                $this->catalogs->overlay($release, $operator);
            } else {
                // A language the release no longer ships stays as it was.
                $release = $operator;
            }

            $this->fs->write($target, $this->catalogs->render($release));
        } catch (Throwable) {
            // Never lose an installation's translations to a parse error:
            // fall back to what updating has always done.
            $this->fs->copy($backup, $target);
        }
    }
}
