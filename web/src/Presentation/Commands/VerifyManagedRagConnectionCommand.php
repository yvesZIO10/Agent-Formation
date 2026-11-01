<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\ORM\EntityManagerInterface;
use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagAssistantReference;
use Rag\Application\Services\RagPlatformReadinessService;
use Rag\Domain\Repositories\RagAssistantBindingRepositoryInterface;
use Rag\Infrastructure\Pinecone\PineconeClientException;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** Checks only provider connectivity; never changes files or applies operations. */
#[AsCommand(name: 'app:rag:verify-connection')]
final class VerifyManagedRagConnectionCommand extends Command
{
    public function __construct(
        private readonly ManagedRagProviderInterface $provider,
        private readonly RagAssistantBindingRepositoryInterface $assistants,
        private readonly RagPlatformReadinessService $readiness,
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('workspace', null, InputOption::VALUE_REQUIRED, 'Workspace whose existing Assistant connection should be checked.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->readiness->platform()['ready']) {
            $output->writeln('RAG_PLATFORM_CONFIGURATION_REQUIRED');
            return Command::FAILURE;
        }
        try {
            $workspaceId = new Id((string) $input->getOption('workspace'));
        } catch (\Throwable) {
            $output->writeln('WORKSPACE_INVALID');
            return Command::INVALID;
        }
        $assistant = $this->assistants->findForWorkspace($workspaceId);
        if ($assistant === null) {
            $output->writeln('ASSISTANT_UNAVAILABLE');
            return Command::FAILURE;
        }
        try {
            $this->provider->listOperations($workspaceId, new RagAssistantReference(
                'pinecone', $assistant->getAssistantName(), $assistant->getDataHost(),
                $assistant->getRegion(), $assistant->getStatus()->value,
            ), maxPages: 1, maxItems: 1);
            $output->writeln('PINECONE_CONNECTION_VERIFIED');
            return Command::SUCCESS;
        } catch (PineconeClientException $error) {
            $output->writeln($error->safeCode);
            return Command::FAILURE;
        } finally {
            $this->em->flush();
        }
    }
}
