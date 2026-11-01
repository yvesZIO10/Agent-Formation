<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Rag\Application\Contracts\ManagedRagProviderInterface;
use Rag\Application\Contracts\RagContextQuery;
use Rag\Application\Contracts\RagFileUpsert;
use Rag\Application\Contracts\RagProviderOperation;
use Rag\Application\Contracts\RagRetrievalScope;
use Rag\Application\Services\OpaqueRagReferenceService;
use Rag\Application\Services\RagPlatformReadinessService;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\FileSystem\FileRemovalPurpose;
use Shared\Infrastructure\FileSystem\SafeFileRemover;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** Isolated provider smoke test containing no customer or SharePoint data. */
#[AsCommand(name: 'app:rag:smoke-test')]
final class ManagedRagSmokeTestCommand extends Command
{
    public function __construct(
        private readonly ManagedRagProviderInterface $provider,
        private readonly OpaqueRagReferenceService $references,
        private readonly RagPlatformReadinessService $readiness,
        private readonly WorkspaceRepositoryInterface $workspaces,
        private readonly SafeFileRemover $files = new SafeFileRemover(),
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'timeout',
            null,
            InputOption::VALUE_REQUIRED,
            'Maximum wait for each provider operation, in seconds (30-300).',
            '180',
        );
        $this->addOption(
            'workspace',
            null,
            InputOption::VALUE_REQUIRED,
            'Enabled pilot workspace used only to apply its circuit-breaker policy.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $timeout = filter_var($input->getOption('timeout'), FILTER_VALIDATE_INT);
        if (!is_int($timeout) || $timeout < 30 || $timeout > 300) {
            $output->writeln('<error>Invalid smoke-test timeout.</error>');
            return Command::INVALID;
        }

        if (!$this->readiness->platform()['ready']) {
            $output->writeln('<comment>Managed RAG is not operational. Configure the provider secrets and API contract first.</comment>');
            return Command::FAILURE;
        }

        $workspaceOption = trim((string) $input->getOption('workspace'));
        if ($workspaceOption === '') {
            $output->writeln('<error>An enabled pilot workspace is required for the smoke test.</error>');
            return Command::INVALID;
        }
        try {
            $workspace = $this->workspaces->ofId(new Id($workspaceOption));
        } catch (Throwable) {
            $output->writeln('<error>The requested pilot workspace is unavailable.</error>');
            return Command::INVALID;
        }
        if (!$this->readiness->workspace($workspace)['ready']) {
            $output->writeln('<comment>Managed RAG is not enabled for this pilot workspace.</comment>');
            return Command::FAILURE;
        }

        // The remote assistant and file below remain isolated and are deleted.
        // We use the selected workspace only so the normal circuit breaker and
        // its enablement policy are exercised rather than bypassed.
        $workspaceId = $workspace->getId();
        $suffix = strtolower(substr(bin2hex(random_bytes(12)), 0, 20));
        $assistant = null;
        $providerFileId = 'smoke_' . $suffix;
        $path = $this->files->temporaryFile('avw-rag-smoke-');
        if (!is_string($path)) {
            throw new RuntimeException('Unable to create an isolated smoke file.');
        }
        $needle = 'AVATAWORK_SMOKE_' . strtoupper($suffix);

        try {
            if (file_put_contents(
                $path,
                "Synthetic Avatawork provider check. Retrieval token: {$needle}.\n",
                LOCK_EX,
            ) === false) {
                throw new RuntimeException('Unable to prepare the isolated smoke file.');
            }

            $output->writeln('1/5 Creating an isolated EU assistant…');
            $assistant = $this->provider->ensureAssistant(
                $workspaceId,
                'avw-smoke-' . $suffix,
                'eu',
            );

            $workspaceRef = $this->references->reference('workspace', (string) $workspaceId);
            $tenantRef = $this->references->reference('tenant', 'synthetic-smoke-tenant');
            $bindingRef = $this->references->reference('binding', 'synthetic-smoke-binding');
            $documentRef = $this->references->reference('document', 'synthetic-smoke-document-' . $suffix);

            $output->writeln('2/5 Uploading the synthetic document…');
            $operation = $this->provider->upsertFile(
                $workspaceId,
                $assistant,
                new RagFileUpsert(
                    $providerFileId,
                    $path,
                    $providerFileId . '.txt',
                    [
                        'workspace_ref' => $workspaceRef,
                        'tenant_ref' => $tenantRef,
                        'binding_ref' => $bindingRef,
                        'document_ref' => $documentRef,
                        'version' => 1,
                        'acl_version' => 1,
                        'classification' => 'internal',
                        'untrusted_external_content' => true,
                    ],
                    'smoke-upsert-' . $suffix,
                ),
            );
            $this->waitForOperation($workspaceId, $assistant, $operation, $timeout);

            $output->writeln('3/5 Retrieving the synthetic token…');
            $context = $this->provider->retrieveContext(
                $workspaceId,
                $assistant,
                new RagContextQuery(
                    'What is the exact Avatawork smoke retrieval token?',
                    new RagRetrievalScope(
                        $workspaceRef,
                        [$tenantRef],
                        [$bindingRef],
                        [$documentRef],
                        1,
                    ),
                    4,
                    1024,
                ),
            );
            $retrieved = false;
            foreach ($context->snippets as $snippet) {
                if (str_contains($snippet->content, $needle)) {
                    $retrieved = true;
                    break;
                }
            }
            if (!$retrieved) {
                throw new RuntimeException('The provider did not return the isolated smoke token.');
            }

            $output->writeln('4/5 Deleting the synthetic document…');
            $deletion = $this->provider->deleteFile($workspaceId, $assistant, $providerFileId);
            $this->waitForOperation($workspaceId, $assistant, $deletion, $timeout);

            $output->writeln('5/5 Deleting the isolated assistant…');
            $this->provider->deleteAssistant($workspaceId, $assistant);
            $assistant = null;

            $output->writeln('<info>Managed RAG smoke test passed and its remote test data was removed.</info>');
            return Command::SUCCESS;
        } catch (Throwable $error) {
            $output->writeln('<error>Managed RAG smoke test failed safely: ' . $this->safeFailure($error) . '</error>');
            return Command::FAILURE;
        } finally {
            $this->files->removeFile($path, FileRemovalPurpose::TEMPORARY);
            if ($assistant !== null) {
                try {
                    $this->provider->deleteAssistant($workspaceId, $assistant);
                } catch (Throwable) {
                    $output->writeln('<comment>Remote cleanup requires operator review.</comment>');
                }
            }
        }
    }

    private function waitForOperation(
        Id $workspaceId,
        \Rag\Application\Contracts\RagAssistantReference $assistant,
        RagProviderOperation $operation,
        int $timeoutSeconds,
    ): void {
        $deadline = microtime(true) + $timeoutSeconds;
        $current = $operation;
        while (!in_array($current->status, ['completed', 'failed'], true)) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('The provider operation timed out.');
            }
            usleep(2_000_000);
            $current = $this->provider->describeOperation(
                $workspaceId,
                $assistant,
                $current->operationId,
            );
        }
        if ($current->status !== 'completed') {
            throw new RuntimeException($current->safeErrorCode ?? 'Provider operation failed.');
        }
    }

    private function safeFailure(Throwable $error): string
    {
        $message = strtoupper($error->getMessage());
        return preg_match('/^[A-Z0-9_. -]{3,96}$/', $message) === 1
            ? $message
            : 'PROVIDER_CHECK_FAILED';
    }
}
