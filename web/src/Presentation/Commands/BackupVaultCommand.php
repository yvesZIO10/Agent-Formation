<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Easy\Container\Attributes\Inject;
use Shared\Infrastructure\Backup\BackupFileMirror;
use Shared\Infrastructure\Backup\BackupVault;
use Shared\Infrastructure\FileSystem\ObjectStorage\ObjectStorageConfiguration;
use Shared\Infrastructure\FileSystem\ObjectStorage\S3ClientFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use RuntimeException;
use Aws\S3\S3Client;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'app:backup:vault',
    description: 'Stores, fetches, lists or prunes encrypted backups in the off-site bucket; mirrors the user files.',
)]
final class BackupVaultCommand extends Command
{
    private const ACTIONS = ['store', 'fetch', 'list', 'mirror-files', 'restore-files', 'prune'];

    private bool $replaceExisting = false;

    /** @param array<string, mixed> $backup The "config.backup" array. */
    public function __construct(
        private S3ClientFactory $clients,
        #[Inject('config.backup')]
        private array $backup,
        #[Inject('config.environment')]
        private string $environment,
        private ?ObjectStorageConfiguration $application = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'action',
                InputArgument::REQUIRED,
                'store (reads standard input), fetch (writes standard output), list,'
                . ' mirror-files <set> (C2-07), restore-files <set>, prune <days> (C2-08).',
            )
            ->addArgument('name', InputArgument::OPTIONAL, 'Backup name: <timestamp>/<artifact>, a set, or days.', '')
            ->addOption('replace-existing', null, InputOption::VALUE_NONE, 'restore-files: overwrite present objects.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Standard output carries the backup itself when fetching: messages
        // go to the error output.
        $messages = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $this->replaceExisting = (bool) $input->getOption('replace-existing');

        try {
            $vault = new BackupVault(
                new ObjectStorageConfiguration($this->backup),
                $this->clients,
                $this->environment,
            );

            return $this->perform(
                $vault,
                (string) $input->getArgument('action'),
                (string) $input->getArgument('name'),
                $output,
                $messages,
            );
        } catch (Throwable $exception) {
            $messages->writeln('ERROR: ' . substr($exception->getMessage(), 0, 300));

            return Command::FAILURE;
        }
    }

    private function perform(
        BackupVault $vault,
        string $action,
        string $name,
        OutputInterface $output,
        OutputInterface $messages,
    ): int {
        if ($action === 'store') {
            $messages->writeln('stored ' . $name . ' ' . $vault->store($name, STDIN) . ' bytes');

            return Command::SUCCESS;
        }

        if ($action === 'fetch') {
            $messages->writeln('fetched ' . $name . ' ' . $vault->fetch($name, STDOUT) . ' bytes');

            return Command::SUCCESS;
        }

        if ($action === 'mirror-files') {
            $bucket = $this->application()->bucket;
            $mirror = new BackupFileMirror($vault);
            $report = $mirror->mirror($name, $this->applicationClient(), $bucket, $this->prefixes());
            $messages->writeln(sprintf(
                'mirrored %s: %d objects, %d copied (%d bytes), the others unchanged',
                $name,
                $report['objects'],
                $report['copied'],
                $report['bytes'],
            ));

            return Command::SUCCESS;
        }

        if ($action === 'restore-files') {
            $bucket = $this->application()->bucket;
            $mirror = new BackupFileMirror($vault);
            $report = $mirror->restore($name, $this->applicationClient(), $bucket, $this->replaceExisting);
            $messages->writeln(
                sprintf('restored %s: %d objects (%d bytes)', $name, $report['restored'], $report['bytes'])
            );

            return Command::SUCCESS;
        }

        if ($action === 'prune') {
            $deleted = $vault->prune((int) $name);
            $messages->writeln(
                'pruned ' . count($deleted) . ' set(s)' . ($deleted ? ': ' . implode(', ', $deleted) : '')
            );

            return Command::SUCCESS;
        }

        if ($action !== 'list') {
            $messages->writeln('ERROR: unknown action, expected ' . implode(', ', self::ACTIONS) . '.');

            return Command::INVALID;
        }

        foreach ($vault->list($name) as $object => $size) {
            $output->writeln($object . "\t" . $size);
        }

        return Command::SUCCESS;
    }

    /** The bucket of the application, where the user files live. */
    private function application(): ObjectStorageConfiguration
    {
        if ($this->application === null || !$this->application->usesObjectStorage()) {
            throw new RuntimeException('The application does not use an object storage: there are no files to mirror.');
        }

        return $this->application;
    }

    private function applicationClient(): S3Client
    {
        return $this->clients->internal($this->application());
    }

    /** @return list<string> */
    private function prefixes(): array
    {
        return [
            ObjectStorageConfiguration::PREFIX_UPLOADS . '/',
            ObjectStorageConfiguration::PREFIX_PRIVATE_UPLOADS . '/',
            ObjectStorageConfiguration::PREFIX_PRIVATE_EMBEDDINGS . '/',
        ];
    }
}
