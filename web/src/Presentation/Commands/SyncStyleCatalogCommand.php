<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Preset\Application\Commands\CreatePresetCommand;
use Preset\Application\Commands\UpdatePresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Repositories\PresetRepositoryInterface;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Type;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\FileSystem\CdnInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Charge les styles fournis par Avatawork depuis data/styles.yml.
 * Idempotent : un style existant du même nom est mis à jour, jamais dupliqué.
 * La vignette data/styles/<titre>.jpg est envoyée sur le CDN la première fois
 * (ou si `image:` est absent et que le style n'en a pas encore).
 */
#[AsCommand(name: 'app:sync:style-catalog')]
class SyncStyleCatalogCommand extends Command
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PresetRepositoryInterface $presets,
        private CdnInterface $cdn,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $entries = Yaml::parseFile(dirname(__DIR__, 3) . '/data/styles.yml');

        $existing = [];
        foreach ($this->presets->filterByType(Type::STYLE)->filterByScope(Scope::SYSTEM) as $preset) {
            /** @var PresetEntity $preset */
            $existing[$preset->getTitle()->value] = $preset;
        }

        foreach ($entries as $entry) {
            $title = (string) $entry['title'];
            $template = trim((string) $entry['template']);

            if (isset($existing[$title])) {
                $current = trim((string) $existing[$title]->getImage()->value);
                $cmd = new UpdatePresetCommand((string) $existing[$title]->getId()->getValue());
                $cmd->setDescription($entry['description'] ?? null);
                $cmd->setTemplate($template);
                $cmd->setColor($entry['color'] ?? null);
                $cmd->setImage($entry['image'] ?? ($current !== '' ? $current : $this->uploadThumbnail($title)));
                $cmd->setStatus(1);
                $this->dispatcher->dispatch($cmd);
                $output->writeln("<info>#$title</info> mis à jour");
                continue;
            }

            $cmd = new CreatePresetCommand(Type::STYLE->value, $title);
            $cmd->setScope(Scope::SYSTEM);
            $cmd->setStatus(1);
            $cmd->setDescription($entry['description'] ?? null);
            $cmd->setTemplate($template);
            $cmd->setColor($entry['color'] ?? null);
            $cmd->setImage($entry['image'] ?? $this->uploadThumbnail($title));
            $this->dispatcher->dispatch($cmd);
            $output->writeln("<info>#$title</info> créé");
        }

        return Command::SUCCESS;
    }

    private function uploadThumbnail(string $title): ?string
    {
        $path = dirname(__DIR__, 3) . "/data/styles/$title.jpg";
        if (!is_file($path)) {
            return null;
        }

        $key = $this->cdn->generatePath('jpg');
        $this->cdn->write($key, (string) file_get_contents($path));

        return $this->cdn->getUrl($key);
    }
}
