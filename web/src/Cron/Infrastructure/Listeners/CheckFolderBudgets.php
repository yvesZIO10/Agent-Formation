<?php

declare(strict_types=1);

namespace Cron\Infrastructure\Listeners;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Billing\Application\Services\CreditConsumption;
use Cron\Domain\Events\CronEvent;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Security\CanonicalPublicUrl;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Email\EmailService;
use Shared\Infrastructure\I18n\LocaleTranslator;
use Shared\Infrastructure\Notifications\Notifications;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * A client folder that reaches 80 % then 100 % of its monthly budget tells the workspace's owner, once per threshold
 * and per month, in the bell and by e-mail (t29). Only a warning: nothing is stopped.
 */
final class CheckFolderBudgets
{
    private const THRESHOLDS = [100, 80];

    public function __construct(
        private Connection $db,
        private CreditConsumption $consumption,
        private MissionStore $store,
        private EntityManagerInterface $em,
        private EmailService $email,
        private CanonicalPublicUrl $urls,
        private LocaleTranslator $locales,
        private ?Notifications $notifications = null,
    ) {
    }

    public function __invoke(CronEvent $event): void
    {
        $folders = $this->db->fetchAllAssociative('SELECT id, workspace_id, name, monthly_credit_budget FROM work_folder WHERE monthly_credit_budget > 0 AND deleted_at IS NULL');
        if ($folders === []) {
            return;
        }
        $month = date('Y-m');
        $entries = [];
        foreach ($folders as $row) {
            try {
                $ws = Uuid::fromBytes((string) $row['workspace_id'])->toString();
                $id = Uuid::fromBytes((string) $row['id'])->toString();
                // ponytail: the month's entries are read again each tick, per workspace with a budget; cache them if it shows.
                $entries[$ws] ??= $this->consumption->entries($ws, ...CreditConsumption::period('month'));
                $tree = $this->consumption->folderTree($ws, $id);
                $spent = CreditConsumption::summary(array_values(array_filter($entries[$ws], fn (array $e): bool => in_array($e['folder_id'], $tree, true))))['total'];
                $share = (int) floor($spent * 100 / (float) $row['monthly_credit_budget']);
                $reached = self::reached($share);
                if ($reached === []) {
                    continue;
                }
                // The highest threshold reached is the one said; a lower one passed in the same jump is not said after it.
                $key = fn (int $t): string => 'folder-budget:' . $id . ':' . $month . ':' . $t;
                if ($this->store->byKey('folder_budget_alert', $ws, $key($reached[0]))) {
                    continue;
                }
                $workspace = $this->em->find(WorkspaceEntity::class, new Id($ws));
                if (!$workspace instanceof WorkspaceEntity) {
                    continue;
                }
                $owner = $workspace->getOwner();
                foreach ($reached as $t) {
                    if (!$this->store->byKey('folder_budget_alert', $ws, $key($t))) {
                        $this->store->create('folder_budget_alert', $ws, (string) $owner->getId(), $key($t), ['share' => $share, 'spent' => $spent], null, 'done');
                    }
                }
                $this->tell($owner, $ws, $id, (string) $row['name'], $share, $spent, (float) $row['monthly_credit_budget']);
            } catch (\Throwable $error) {
                // A folder's warning must never stop the cron's other work.
                error_log('folder budget: ' . $error->getMessage());
            }
        }
    }

    /** The thresholds a share has reached, the highest first: the one to say, then those it passed on the way. @return list<int> */
    public static function reached(int $share): array
    {
        return array_values(array_filter(self::THRESHOLDS, fn (int $t): bool => $share >= $t));
    }

    private function tell(\User\Domain\Entities\UserEntity $owner, string $workspaceId, string $folderId, string $name, int $share, float $spent, float $budget): void
    {
        $locale = $owner->getLanguage()->value;
        $format = fn (float $credits): string => number_format($credits, 0, ',', ' ');
        $this->notifications?->notify(
            (string) $owner->getId(),
            $workspaceId,
            'budget',
            $this->locales->within($locale, fn (): string => __('“:name” has used :share % of its monthly budget.', [':name' => $name, ':share' => $share])),
            '/app/work-folders/' . $folderId,
        );
        $this->email->sendTemplate($owner->requireContactEmail()->value, '@emails/folder-budget.twig', [
            'locale' => $locale,
            'name' => $name,
            'share' => $share,
            'spent' => $format($spent),
            'budget' => $format($budget),
            'folder_url' => $this->urls->forPath('/app/work-folders/' . $folderId),
        ]);
    }
}
