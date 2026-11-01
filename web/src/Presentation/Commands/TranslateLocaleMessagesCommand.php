<?php

declare(strict_types=1);

namespace Presentation\Commands;

use InvalidArgumentException;
use Shared\Infrastructure\I18n\Catalog\CatalogRepository;
use Shared\Infrastructure\I18n\Catalog\PluralRules;
use Shared\Infrastructure\I18n\LocaleSettings;
use Shared\Infrastructure\I18n\Target\Target;
use Shared\Infrastructure\I18n\Target\TargetLocator;
use Shared\Infrastructure\I18n\Translation\CatalogTranslator;
use Shared\Infrastructure\I18n\Translation\OpenAiTranslator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Fills empty entries in the locale catalogs using a language model.
 *
 * Meant for maintainers preparing a release and equally for an operator who
 * has changed some wording and wants the other languages caught up. The API
 * key it asks for is the person's own, used for this run only: it is never
 * written to .env, to the options table or to the log, and it has nothing to
 * do with the AI providers configured in the admin area.
 */
#[AsCommand(
    name: 'app:locale:translate',
    description: 'Translate the missing locale strings with an AI model'
)]
class TranslateLocaleMessagesCommand extends Command
{
    private const ENV_KEYS = ['AVATAWORK_TRANSLATOR_API_KEY', 'OPENAI_API_KEY'];

    /**
     * Stands for every language in the picker. No locale code can collide with
     * it: codes are `xx-XX`.
     */
    private const ALL_LANGUAGES = 'all';

    public function __construct(
        private TargetLocator $locator,
        private CatalogRepository $catalogs,
        private CatalogTranslator $translator,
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
                'Language to translate, e.g. tr-TR; repeatable'
            )
            ->addOption(
                'all',
                'a',
                InputOption::VALUE_NONE,
                'Translate every language the target has a catalog for'
            )
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Target to translate: "core" or a package name; repeatable'
            )
            ->addOption(
                'path',
                'p',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'Translate the catalogs of an arbitrary directory; repeatable'
            )
            ->addOption(
                'locale-dir',
                null,
                InputOption::VALUE_REQUIRED,
                'Where --path keeps its catalogs (default: <path>/locale)'
            )
            ->addOption(
                'domain',
                null,
                InputOption::VALUE_REQUIRED,
                'Gettext domain for --path (default: read from composer.json)'
            )
            ->addOption(
                'api-key',
                null,
                InputOption::VALUE_REQUIRED,
                'API key for this run. Also read from '
                    . implode(' or ', self::ENV_KEYS)
                    . ', otherwise asked for. Never stored.'
            )
            ->addOption(
                'model',
                'm',
                InputOption::VALUE_REQUIRED,
                'Model to use',
                OpenAiTranslator::DEFAULT_MODEL
            )
            ->addOption(
                'base-url',
                null,
                InputOption::VALUE_REQUIRED,
                'OpenAI-compatible endpoint',
                OpenAiTranslator::DEFAULT_BASE_URL
            )
            ->addOption(
                'temperature',
                null,
                InputOption::VALUE_REQUIRED,
                'Sampling temperature',
                '0.2'
            )
            ->addOption(
                'batch-size',
                'b',
                InputOption::VALUE_REQUIRED,
                'Strings per request',
                '20'
            )
            ->addOption(
                'concurrency',
                'c',
                InputOption::VALUE_REQUIRED,
                'Requests in flight at once',
                '4'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Retranslate entries that already have a translation'
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Report what would be translated and stop'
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
        $io->title('Translate locale messages');

        try {
            $targets = $this->targets($input, $io);
            $work = $this->plan($targets, $input, $io);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        }

        if (!$work) {
            $io->success('Every catalog is already complete.');

            return Command::SUCCESS;
        }

        $this->report($work, $input, $io);

        if ($input->getOption('dry-run')) {
            $io->note('Dry run: nothing was sent and nothing was written.');

            return Command::SUCCESS;
        }

        if ($input->isInteractive() && !$io->confirm('Start translating?', true)) {
            return Command::SUCCESS;
        }

        $apiKey = $this->apiKey($input, $io);

        if (!$apiKey) {
            $io->error('No API key given, so there is nothing to translate with.');

            return Command::INVALID;
        }

        $api = new OpenAiTranslator(
            $apiKey,
            (string) $input->getOption('model'),
            (string) $input->getOption('base-url'),
            (float) $input->getOption('temperature'),
        );

        return $this->translateAll($api, $work, $input, $output, $io);
    }

    /**
     * @param array<int,array{target:Target,language:string,pending:int}> $work
     */
    private function translateAll(
        OpenAiTranslator $api,
        array $work,
        InputInterface $input,
        OutputInterface $output,
        SymfonyStyle $io
    ): int {
        $options = [
            'batchSize' => (int) $input->getOption('batch-size'),
            'concurrency' => (int) $input->getOption('concurrency'),
            'force' => (bool) $input->getOption('force'),
        ];

        $rows = [];
        $failures = [];
        $verbose = $output->isVerbose();

        foreach ($work as $item) {
            $target = $item['target'];
            $language = $item['language'];

            $io->section(sprintf('%s — %s', $target->key, $language));

            $catalog = $this->catalogs->load($target, $language);

            if (!$catalog) {
                continue;
            }

            $io->progressStart($item['pending']);
            $shown = 0;

            $result = $this->translator->translate(
                $api,
                $target,
                $language,
                $catalog,
                $options,
                function (int $done) use ($io, &$shown): void {
                    $io->progressAdvance($done - $shown);
                    $shown = $done;
                },
                function (string $original, string $why) use (&$failures, $language): void {
                    $failures[] = [$language, $this->shorten($original), $why];
                },
                $verbose
                    ? function (string $original, string $result) use ($io): void {
                        $io->writeln(sprintf(
                            "\n  <fg=gray>%s</> → %s",
                            $this->shorten($original),
                            $this->shorten($result)
                        ));
                    }
                    : null
            );

            $io->progressFinish();

            $rows[] = [
                $target->key,
                $language,
                $result['translated'],
                $result['failed'],
                $result['pending'] - $result['failed'],
            ];
        }

        $io->newLine();
        $io->table(
            ['Target', 'Language', 'Translated', 'Failed', 'Still missing'],
            $rows
        );

        if ($failures) {
            $io->warning(sprintf(
                '%d strings were left untranslated because the answer could '
                    . 'not be trusted. Re-run to try them again.',
                count($failures)
            ));

            $io->table(['Language', 'String', 'Reason'], array_slice($failures, 0, 25));

            if (count($failures) > 25) {
                $io->text(sprintf('… and %d more.', count($failures) - 25));
            }
        }

        if (!$input->getOption('no-build')) {
            $this->build($output, $io);
        }

        $io->success('Done.');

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

        if ($keys = $input->getOption('target')) {
            return $targets + $this->locator->resolve($keys);
        }

        if ($targets) {
            return $targets;
        }

        $available = $this->locator->all();

        if (count($available) === 1 || !$input->isInteractive()) {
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

        $io->text('Pick one or several, separated by commas.');

        return $this->locator->resolve((array) $io->choice(
            'Which targets should be translated?',
            $choices,
            Target::KIND_CORE,
            true
        ));
    }

    /**
     * Work out what is missing before spending anything.
     *
     * @param Target[] $targets
     * @return array<int,array{target:Target,language:string,pending:int}>
     */
    private function plan(
        array $targets,
        InputInterface $input,
        SymfonyStyle $io
    ): array {
        $work = [];

        foreach ($targets as $target) {
            foreach ($this->languages($target, $input, $io) as $language) {
                $catalog = $this->catalogs->load($target, $language);

                if (!$catalog) {
                    continue;
                }

                $rules = PluralRules::forCatalog($catalog, $language);

                $pending = $input->getOption('force')
                    ? count($catalog->getTranslations())
                    : $this->catalogs->untranslatedCount($catalog, $rules->count);

                if ($pending) {
                    $work[] = [
                        'target' => $target,
                        'language' => $language,
                        'pending' => $pending,
                    ];
                }
            }
        }

        return $work;
    }

    /**
     * @return string[]
     */
    private function languages(
        Target $target,
        InputInterface $input,
        SymfonyStyle $io
    ): array {
        $available = $target->languages();

        // Neither is a real translation target: `default` is the template and
        // English is what the msgids already say.
        $translatable = array_values(array_filter(
            $available,
            // `default` is the template catalog, and the source language's
            // msgids already are its translation.
            fn(string $code) => $code !== 'default'
                && $code !== LocaleSettings::SOURCE
        ));

        if ($requested = $input->getOption('lang')) {
            $unknown = array_diff($requested, $available);

            if ($unknown) {
                throw new InvalidArgumentException(sprintf(
                    '%s has no catalog for %s. Run app:locale:extract first, '
                        . 'or pick one of: %s',
                    $target->key,
                    implode(', ', $unknown),
                    implode(', ', $translatable)
                ));
            }

            return $requested;
        }

        if ($input->getOption('all') || !$input->isInteractive()) {
            return $translatable;
        }

        if (!$translatable) {
            return [];
        }

        $choices = [self::ALL_LANGUAGES => sprintf(
            'All %d languages',
            count($translatable)
        )];

        foreach ($translatable as $code) {
            $choices[$code] = sprintf('%s — %s', $code, $this->label($code));
        }

        $io->text('Pick one or several, separated by commas.');

        $selected = (array) $io->choice(
            'Which languages should be translated?',
            $choices,
            null,
            true
        );

        return in_array(self::ALL_LANGUAGES, $selected, true)
            ? $translatable
            : $selected;
    }

    /**
     * @param array<int,array{target:Target,language:string,pending:int}> $work
     */
    private function report(
        array $work,
        InputInterface $input,
        SymfonyStyle $io
    ): void {
        $batchSize = max(1, (int) $input->getOption('batch-size'));
        $rows = [];
        $strings = 0;
        $requests = 0;

        foreach ($work as $item) {
            $batches = (int) ceil($item['pending'] / $batchSize);
            $strings += $item['pending'];
            $requests += $batches;

            $rows[] = [
                $item['target']->key,
                $item['language'],
                $this->label($item['language']),
                $item['pending'],
                $batches,
            ];
        }

        $io->table(
            ['Target', 'Language', 'Name', 'Strings', 'Requests'],
            $rows
        );

        $io->text(sprintf(
            '<options=bold>%d</> strings in <options=bold>%d</> requests to '
                . '<options=bold>%s</> at %s. Retries are extra.',
            $strings,
            $requests,
            $input->getOption('model'),
            $input->getOption('base-url')
        ));
    }

    /**
     * The key is never persisted: it lives in this process and nowhere else.
     */
    private function apiKey(InputInterface $input, SymfonyStyle $io): ?string
    {
        $key = $input->getOption('api-key');

        if ($key) {
            return trim((string) $key);
        }

        foreach (self::ENV_KEYS as $name) {
            $value = env($name);

            if ($value) {
                $io->text(sprintf('Using the API key from %s.', $name));

                return trim((string) $value);
            }
        }

        if (!$input->isInteractive()) {
            return null;
        }

        $io->newLine();
        $io->text([
            'This needs an API key for ' . $input->getOption('base-url') . '.',
            'It is used for this run only — not saved to .env, to your '
                . 'settings, or to the log — and it is separate from the AI '
                . 'keys configured in the admin area.',
        ]);

        $question = new Question('API key: ');
        $question->setHidden(true);
        $question->setHiddenFallback(false);

        $key = $io->askQuestion($question);

        return $key ? trim((string) $key) : null;
    }

    private function label(string $code): string
    {
        foreach ($this->localeSettings->all() as $locale) {
            if (($locale['code'] ?? null) === $code) {
                return $locale['label'] ?? $code;
            }
        }

        return \Locale::getDisplayName(str_replace('-', '_', $code), 'en') ?: $code;
    }

    private function shorten(string $text, int $length = 60): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return mb_strlen($text) > $length
            ? mb_substr($text, 0, $length - 1) . '…'
            : $text;
    }

    private function build(OutputInterface $output, SymfonyStyle $io): void
    {
        $application = $this->getApplication();

        if (!$application || !$application->has('app:locale:build')) {
            return;
        }

        $io->section('Browser catalogs');
        $application->find('app:locale:build')->run(new ArrayInput([]), $output);
    }
}
