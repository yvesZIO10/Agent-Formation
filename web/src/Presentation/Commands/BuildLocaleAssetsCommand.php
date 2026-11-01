<?php

declare(strict_types=1);

namespace Presentation\Commands;

use RuntimeException;
use Shared\Infrastructure\I18n\Catalog\BrowserCatalogBuilder;
use Shared\Infrastructure\I18n\LocaleSettings;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Writes the per-locale dictionaries the browser loads.
 *
 * `app:locale:extract` and `app:locale:translate` both call this at the end,
 * and clearing the cache rebuilds them too, so it rarely has to be run by
 * hand — but it is what to run after editing a `.po` file directly.
 */
#[AsCommand(
    name: 'app:locale:build',
    description: 'Build the browser locale catalogs served from the web root'
)]
class BuildLocaleAssetsCommand extends Command
{
    public function __construct(
        private BrowserCatalogBuilder $builder,
        private LocaleSettings $localeSettings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'lang',
                'l',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Only build these languages; repeatable'
            )
            ->addOption(
                'enabled',
                'e',
                InputOption::VALUE_NONE,
                'Only build the languages that are switched on'
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);

        try {
            $result = $this->builder->build($this->selected($input));
        } catch (RuntimeException $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $rows = array_map(
            fn(array $row) => [
                $row['code'],
                $row['file'] ?? '—',
                $row['strings'],
                $row['file'] ? $this->size($row['bytes']) : 'no catalog',
            ],
            $result['built']
        );

        $io->table(['Locale', 'File', 'Strings', 'Size'], $rows);

        if ($result['removed']) {
            $io->text(sprintf(
                'Removed %d stale file(s).',
                count($result['removed'])
            ));
        }

        $io->text(sprintf('Written to %s', $this->builder->directory()));

        return Command::SUCCESS;
    }

    /**
     * @return string[] The locale codes to build, empty for all of them
     */
    private function selected(InputInterface $input): array
    {
        if ($requested = $input->getOption('lang')) {
            return $requested;
        }

        if (!$input->getOption('enabled')) {
            // Every language by default: a file is a few kilobytes, and
            // building them all means switching a language on in the admin
            // area works straight away instead of needing another command.
            return [];
        }

        return $this->localeSettings->enabledCodes();
    }

    private function size(int $bytes): string
    {
        return $bytes < 1024
            ? $bytes . ' B'
            : round($bytes / 1024, 1) . ' KB';
    }
}
