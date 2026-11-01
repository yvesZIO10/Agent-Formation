<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Billing\Application\Commands\ListPlansCommand;
use Billing\Application\Commands\UpdatePlanCommand;
use Billing\Domain\Entities\PlanEntity;
use Category\Application\Commands\CreateCategoryCommand;
use Category\Application\Commands\ListCategoriesCommand;
use Category\Domain\Entities\CategoryEntity;
use Preset\Application\Commands\CreatePresetCommand;
use Preset\Application\Commands\UpdatePresetCommand;
use Preset\Application\Services\SystemPresetCatalogService;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Traversable;

#[AsCommand(name: 'app:sync:writer-preset-catalog')]
class SyncWriterPresetCatalogCommand extends Command
{
    /** @var array<int,CategoryEntity>|null */
    private ?array $categories = null;

    public function __construct(
        private Dispatcher $dispatcher,
        private PresetRepositoryInterface $presets,
        private SystemPresetCatalogService $catalog,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'sync-plans',
            null,
            InputOption::VALUE_NONE,
            'Replace explicit preset allowlists with the new visible writer catalog.'
        );
    }

    /**
     * @throws NoHandlerFoundException
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $entries = $this->catalog->getVisibleEntries();
        $currentSystemPresets = iterator_to_array(
            $this->presets
                ->sort(\Shared\Domain\ValueObjects\SortDirection::ASC, \Preset\Domain\ValueObjects\SortParameter::POSITION)
                ->filterByScope(Scope::SYSTEM)
        );

        $usedIds = [];
        $activeIds = [];

        foreach ($entries as $entry) {
            $category = $this->findOrCreateCategory($entry['category']);
            $preset = $this->findMatchingPreset($currentSystemPresets, $entry, $usedIds);

            if ($preset) {
                $preset = $this->syncPreset($preset, $entry, $category, $output);
            } else {
                $preset = $this->createPreset($entry, $category, $output);
            }

            $usedIds[(string) $preset->getId()] = true;
            $activeIds[] = (string) $preset->getId();
        }

        foreach ($currentSystemPresets as $preset) {
            if (in_array((string) $preset->getId(), $activeIds, true)) {
                continue;
            }

            if ($preset->getStatus()->value !== 0) {
                $cmd = new UpdatePresetCommand((string) $preset->getId());
                $cmd->setStatus(0);
                $this->dispatcher->dispatch($cmd);
                $output->writeln(sprintf(
                    '<comment>•</comment> Deactivated preset <options=bold>%s</>',
                    $preset->getTitle()->value
                ));
            }
        }

        if ((bool) $input->getOption('sync-plans')) {
            $this->syncPlanAllowlists($activeIds, $output);
        }

        $output->writeln(sprintf(
            '<info>✓</info> Writer catalog synced: <options=bold>%d</> active presets',
            count($activeIds)
        ));

        return Command::SUCCESS;
    }

    /**
     * @param array<int,PresetEntity> $presets
     * @param array<string,mixed> $entry
     * @param array<string,bool> $usedIds
     */
    private function findMatchingPreset(array $presets, array $entry, array $usedIds): ?PresetEntity
    {
        $matchTitles = array_values(array_filter(array_unique(array_merge(
            $entry['aliases'] ?? [],
            isset($entry['source_title']) && $entry['source_title'] ? [$entry['source_title']] : [],
            [$entry['title']]
        ))));

        foreach ($matchTitles as $title) {
            foreach ($presets as $preset) {
                if (isset($usedIds[(string) $preset->getId()])) {
                    continue;
                }

                if ($preset->getTitle()->value === $title) {
                    return $preset;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string,mixed> $entry
     * @throws NoHandlerFoundException
     */
    private function createPreset(array $entry, CategoryEntity $category, OutputInterface $output): PresetEntity
    {
        $cmd = new CreatePresetCommand($entry['type'], $entry['title']);
        $cmd
            ->setDescription($entry['description'])
            ->setStatus(1)
            ->setTemplate($entry['template'])
            ->setImage($entry['image'])
            ->setColor($entry['color']);

        $cmd->categoryId = $category->getId();
        $cmd->setScope(Scope::SYSTEM);

        /** @var PresetEntity $preset */
        $preset = $this->dispatcher->dispatch($cmd);

        $output->writeln(sprintf(
            '<info>•</info> Created preset <options=bold>%s</>',
            $entry['title']
        ));

        return $preset;
    }

    /**
     * @param array<string,mixed> $entry
     * @throws NoHandlerFoundException
     */
    private function syncPreset(
        PresetEntity $preset,
        array $entry,
        CategoryEntity $category,
        OutputInterface $output
    ): PresetEntity {
        $templateChanged = $preset->getTemplate()->value !== $entry['template'];

        if ($preset->isLocked() && $templateChanged) {
            $replacement = $this->createPreset($entry, $category, $output);

            $cmd = new UpdatePresetCommand((string) $preset->getId());
            $cmd->setStatus(0);
            $this->dispatcher->dispatch($cmd);

            $output->writeln(sprintf(
                '<comment>•</comment> Replaced locked preset <options=bold>%s</>',
                $preset->getTitle()->value
            ));

            return $replacement;
        }

        $cmd = new UpdatePresetCommand((string) $preset->getId());
        $cmd
            ->setTitle($entry['title'])
            ->setDescription($entry['description'])
            ->setStatus(1)
            ->setImage($entry['image'])
            ->setColor($entry['color'])
            ->setCategoryId((string) $category->getId())
            ->setScope(Scope::SYSTEM);

        if (!$preset->isLocked()) {
            $cmd->setTemplate($entry['template']);
        }

        /** @var PresetEntity $updated */
        $updated = $this->dispatcher->dispatch($cmd);

        $output->writeln(sprintf(
            '<info>•</info> Synced preset <options=bold>%s</>',
            $entry['title']
        ));

        return $updated;
    }

    /**
     * @throws NoHandlerFoundException
     */
    private function findOrCreateCategory(string $title): CategoryEntity
    {
        if ($this->categories === null) {
            /** @var Traversable<int,CategoryEntity> $categories */
            $categories = $this->dispatcher->dispatch(new ListCategoriesCommand());
            $this->categories = iterator_to_array($categories);
        }

        foreach ($this->categories as $category) {
            if ($category->getTitle()->value === $title) {
                return $category;
            }
        }

        /** @var CategoryEntity $category */
        $category = $this->dispatcher->dispatch(new CreateCategoryCommand($title));
        $this->categories[] = $category;

        return $category;
    }

    /**
     * @param array<int,string> $activeIds
     * @throws NoHandlerFoundException
     */
    private function syncPlanAllowlists(array $activeIds, OutputInterface $output): void
    {
        /** @var Traversable<int,PlanEntity> $plans */
        $plans = $this->dispatcher->dispatch(new ListPlansCommand());

        foreach ($plans as $plan) {
            $config = $plan->getConfig()->toArray();

            if (($config['presets'] ?? null) === null) {
                continue;
            }

            $config['presets'] = $activeIds;

            $cmd = new UpdatePlanCommand((string) $plan->getId());
            $cmd->setConfig($config);
            $cmd->updateSnapshots = true;
            $this->dispatcher->dispatch($cmd);

            $output->writeln(sprintf(
                '<info>•</info> Resynced preset allowlist for plan <options=bold>%s</>',
                $plan->getTitle()->value
            ));
        }
    }
}
