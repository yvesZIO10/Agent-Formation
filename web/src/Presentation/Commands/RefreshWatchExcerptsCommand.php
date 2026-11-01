<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Watch\Application\Intelligence\WatchContentNormalizer;
use Watch\Domain\Entities\WatchDocumentEntity;
use Watch\Domain\Repositories\WatchDocumentRepositoryInterface;
use Watch\Domain\Services\EvidenceStorageInterface;

/**
 * Rewrites the lead shown for documents collected before excerpts stopped
 * being the opening characters of a stripped page — which is its menu.
 *
 * A collection run would not do it: an unchanged page is skipped at
 * persistence, so its stored excerpt is never rewritten, and re-running would
 * spend provider credits to change nothing. The raw content is already kept
 * for the retention window, so the new lead is recomputed from it and no
 * provider is called at all.
 */
#[AsCommand(name: 'app:watch:refresh-excerpts')]
final class RefreshWatchExcerptsCommand extends Command
{
    public function __construct(
        private WatchDocumentRepositoryInterface $documents,
        private EvidenceStorageInterface $evidence,
        private WatchContentNormalizer $normalizer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum documents to revisit.', '500');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report what would change, write nothing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = max(1, min(5000, (int) $input->getOption('limit')));
        $dryRun = (bool) $input->getOption('dry-run');
        $examined = 0;
        $rewritten = 0;
        $unreadable = 0;

        foreach ($this->documents->withEvidence($limit) as $document) {
            ++$examined;
            $excerpt = $this->excerpt($document);
            if ($excerpt === null) {
                ++$unreadable;
                continue;
            }
            if ($excerpt === $document->getExcerpt()) {
                continue;
            }
            ++$rewritten;
            if (!$dryRun) {
                $document->resummarize($excerpt);
            }
        }

        if (!$dryRun && $rewritten > 0) {
            $this->documents->flush();
        }

        $output->writeln(sprintf(
            'Watch excerpts: examined=%d rewritten=%d unreadable=%d%s',
            $examined,
            $rewritten,
            $unreadable,
            $dryRun ? ' (dry run)' : '',
        ));

        return Command::SUCCESS;
    }

    /** Evidence purged, moved or unreadable must never fail the whole sweep. */
    private function excerpt(WatchDocumentEntity $document): ?string
    {
        $key = $document->getEvidenceKey();
        if ($key === null || $key === '' || !$this->evidence->exists($key)) {
            return null;
        }

        try {
            $content = $this->evidence->read($key);
        } catch (Throwable) {
            return null;
        }

        return $this->normalizer->normalize($content, self::contentType($document, $content))->excerpt;
    }

    /**
     * The content type is not a column, so it is read from the metadata the
     * collection recorded and, failing that, from the evidence itself. Guessing
     * wrong only changes which cleanup rules apply, never the stored document.
     */
    private static function contentType(WatchDocumentEntity $document, string $content): string
    {
        $recorded = $document->getMetadata()['content_type'] ?? null;
        if (is_string($recorded) && trim($recorded) !== '') {
            return $recorded;
        }

        return str_contains(mb_strtolower(mb_substr($content, 0, 2000)), '<html')
            || str_starts_with(ltrim($content), '<')
                ? 'text/html'
                : 'text/markdown';
    }
}
