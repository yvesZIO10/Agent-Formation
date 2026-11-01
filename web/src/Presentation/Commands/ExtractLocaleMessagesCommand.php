<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Gettext\Translations;
use InvalidArgumentException;
use Shared\Infrastructure\I18n\Catalog\CatalogRepository;
use Shared\Infrastructure\I18n\Catalog\Extractor;
use Shared\Infrastructure\I18n\Target\Target;
use Shared\Infrastructure\I18n\LocaleSettings;
use Shared\Infrastructure\I18n\Target\TargetLocator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Collects translatable strings from templates, PHP and JavaScript into the
 * `.po` catalogs.
 *
 * Run it after changing any user-facing string, then `app:locale:translate`
 * to fill in the new entries.
 */
#[AsCommand(
    name: 'app:locale:extract',
    description: 'Extract translatable strings into the locale catalogs'
)]
class ExtractLocaleMessagesCommand extends Command
{
    /** Removing more than this share of a catalog asks for confirmation. */
    private const PRUNE_WARNING_RATIO = 0.1;

    public function __construct(
        private TargetLocator $locator,
        private Extractor $extractor,
        private CatalogRepository $catalogs,
        private LocaleSettings $localeSettings,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Target to extract: "core" or a package name; repeatable'
            )
            ->addOption(
                'all',
                'a',
                InputOption::VALUE_NONE,
                'Extract the core application and every package found'
            )
            ->addOption(
                'path',
                'p',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Scan an arbitrary directory, such as a theme checked out '
                    . 'from its own repository; repeatable'
            )
            ->addOption(
                'locale-dir',
                null,
                InputOption::VALUE_REQUIRED,
                'Where --path should write its catalogs (default: <path>/locale)'
            )
            ->addOption(
                'domain',
                null,
                InputOption::VALUE_REQUIRED,
                'Gettext domain for --path (default: read from composer.json)'
            )
            ->addOption(
                'language',
                'l',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Only these languages; defaults to every catalog that exists, '
                    . 'or to locale.json for a target that has none yet'
            )
            ->addOption(
                'no-prune',
                null,
                InputOption::VALUE_NONE,
                'Keep entries that no longer appear anywhere in the sources'
            )
            ->addOption(
                'no-build',
                null,
                InputOption::VALUE_NONE,
                'Skip rebuilding the browser catalogs afterwards'
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        $io->title('Extract locale messages');

        try {
            $targets = $this->targets($input, $io);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if (!$targets) {
            $io->warning('Nothing selected.');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($targets as $target) {
            $rows[] = $this->extract($target, $input, $io);
        }

        $io->newLine();
        $io->table(
            ['Target', 'Files', 'Strings', 'Added', 'Removed', 'Languages'],
            $rows
        );

        if (!$input->getOption('no-build')) {
            $this->build($input, $output, $io);
        }

        $io->success('Catalogs updated.');

        return Command::SUCCESS;
    }

    /**
     * @return Target[]
     */
    private function targets(InputInterface $input, SymfonyStyle $io): array
    {
        $targets = [];

        foreach ($input->getOption('path') as $path) {
            $target = $this->locator->custom(
                $path,
                $input->getOption('locale-dir'),
                $input->getOption('domain')
            );

            $targets[$target->key] = $target;
        }

        if ($input->getOption('all')) {
            return $targets + $this->locator->all();
        }

        if ($keys = $input->getOption('target')) {
            return $targets + $this->locator->resolve($keys);
        }

        if ($targets) {
            return $targets;
        }

        return $this->ask($input, $io);
    }

    /**
     * @return Target[]
     */
    private function ask(InputInterface $input, SymfonyStyle $io): array
    {
        $available = $this->locator->all();

        if (count($available) === 1) {
            return $available;
        }

        // app:update runs this from the admin area, where there is nobody to
        // answer. Core is the safe default: a package's catalogs belong to the
        // package, and are refreshed when its own sources are scanned.
        if (!$input->isInteractive()) {
            return [Target::KIND_CORE => $this->locator->core()];
        }

        $choices = [
            TargetLocator::ALL => sprintf(
                'Everything — core and all %d packages',
                count($available) - 1
            ),
        ];

        foreach ($available as $key => $target) {
            $choices[$key] = $target->isCore()
                ? $target->label
                : sprintf('%s — %s (%s)', $key, $target->label, $target->kind);
        }

        $io->text([
            'Pick one or several, separated by commas.',
            'Themes under extra/ are built copies that a theme update replaces. '
                . 'To translate a theme in its own repository, pass --path instead.',
        ]);

        $selected = $io->choice(
            'Which targets should be extracted?',
            $choices,
            Target::KIND_CORE,
            true
        );

        return $this->locator->resolve((array) $selected);
    }

    /**
     * @return array{0:string,1:int,2:int,3:string,4:string,5:int}
     */
    private function extract(
        Target $target,
        InputInterface $input,
        SymfonyStyle $io
    ): array {
        $io->section($target->label);

        $translations = Translations::create($target->domain);
        $files = $this->extractor->files($target);

        $io->progressStart(count($files));

        foreach ($files as $file) {
            $this->extractor->scanFile(
                $target,
                $translations,
                $file,
                function ($file, Throwable $e) use ($io): void {
                    $io->newLine();
                    $io->warning(sprintf(
                        'Skipped %s: %s',
                        $file->getPathname(),
                        $e->getMessage()
                    ));
                }
            );

            $io->progressAdvance();
        }

        $io->progressFinish();

        $languages = $this->languages($target, $input);
        $added = 0;
        $removed = 0;

        foreach ($languages as $language) {
            $existing = $this->catalogs->load($target, $language);

            $result = $this->catalogs->merge(
                clone $translations,
                $existing,
                !$input->getOption('no-prune')
            );

            if (!$this->confirmPruning($result, $language, $io, $input)) {
                $result = $this->catalogs->merge(
                    clone $translations,
                    $existing,
                    false
                );
            }

            $this->catalogs->save($target, $language, $result['result']);

            $added = max($added, $result['added']);
            $removed = max($removed, $result['removed']);
        }

        $io->text(sprintf(
            '%d strings in %d files → %d catalogs',
            count($translations->getTranslations()),
            count($files),
            count($languages)
        ));

        return [
            $target->key,
            count($files),
            count($translations->getTranslations()),
            $added ? '+' . $added : '0',
            $removed ? '-' . $removed : '0',
            count($languages),
        ];
    }

    /**
     * @param array{added:int,removed:int,total:int} $result
     */
    private function confirmPruning(
        array $result,
        string $language,
        SymfonyStyle $io,
        InputInterface $input
    ): bool {
        $kept = $result['total'];
        $removed = $result['removed'];

        if (!$removed || !$input->isInteractive()) {
            return true;
        }

        if ($removed < ($kept + $removed) * self::PRUNE_WARNING_RATIO) {
            return true;
        }

        $io->newLine();

        return $io->confirm(
            sprintf(
                'Extraction drops %d of %d entries from %s. That is a lot — '
                    . 'is your working tree complete?',
                $removed,
                $kept + $removed,
                $language
            ),
            false
        );
    }

    /**
     * Which languages to write.
     *
     * A package that has never been extracted has no catalogs yet, so it is
     * seeded from the languages the app itself ships.
     *
     * @return string[]
     */
    private function languages(Target $target, InputInterface $input): array
    {
        if ($requested = $input->getOption('language')) {
            return $requested;
        }

        if ($existing = $target->languages()) {
            return $existing;
        }

        return $this->localeSettings->codes() ?: ['en-US'];
    }

    private function build(
        InputInterface $input,
        OutputInterface $output,
        SymfonyStyle $io
    ): void {
        $application = $this->getApplication();

        if (!$application || !$application->has('app:locale:build')) {
            return;
        }

        $io->section('Browser catalogs');

        $application->find('app:locale:build')->run(
            new ArrayInput([]),
            $output
        );
    }
}
