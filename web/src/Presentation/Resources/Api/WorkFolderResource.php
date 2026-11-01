<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderStatus;
use WorkFolder\Domain\ValueObjects\WorkFolderType;

class WorkFolderResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(
        private WorkFolderEntity $folder,
        private ?array $stats = null
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $folder = $this->folder;
        $parent = $folder->getParent();
        if ($parent !== null && !$this->canSerializeResource($parent)) {
            $parent = null;
        }

        // The readable end of the path, root first. A folder the viewer
        // cannot read hides itself and everything above it, as `parent` does.
        // ponytail: walks parents one by one (Doctrine's identity map shares
        // them across a list); load from work_folder_closure if trees get deep.
        $ancestors = [];
        foreach (array_reverse($folder->getAncestors()) as $ancestor) {
            if (!$this->canSerializeResource($ancestor)) {
                break;
            }
            array_unshift($ancestors, [
                'id' => (string) $ancestor->getId(),
                'type' => $ancestor->getType()->value,
                'name' => $ancestor->getName(),
            ]);
        }
        $rootClient = $folder->getRootClient();
        $readableRoot = $ancestors[0]['id'] ?? null;
        if ($rootClient !== null && $rootClient !== $folder && $readableRoot !== (string) $rootClient->getId()) {
            $rootClient = null;
        }

        $data = [
            'object' => 'work_folder',
            'id' => $folder->getId(),
            'type' => $folder->getType()->value,
            'type_label' => $this->typeLabel($folder),
            'status' => $folder->getStatus()->value,
            'status_label' => $this->statusLabel($folder->getStatus()),
            'name' => $folder->getName(),
            'summary' => $folder->getSummary(),
            'parent' => $parent ? [
                'id' => (string) $parent->getId(),
                'type' => $parent->getType()->value,
                'name' => $parent->getName(),
            ] : null,
            'ancestors' => $ancestors,
            'depth' => count($folder->getAncestors()),
            'root_client' => $rootClient ? [
                'id' => (string) $rootClient->getId(),
                'name' => $rootClient->getName(),
            ] : null,
            'client_profile' => $folder->getType() === WorkFolderType::CLIENT ? [
                'id' => (string) $folder->getId(),
                'name' => $folder->getName(),
                'website' => $folder->getClientWebsite(),
                'industry' => $folder->getClientIndustry(),
                'summary' => $folder->getSummary(),
                'primary_need' => $folder->getClientPrimaryNeed(),
                'brand_kit' => \WorkFolder\Domain\ValueObjects\WorkFolderBrandKit::forScreen($folder->getBrandKit()),
                'monthly_budget' => $folder->getMonthlyCreditBudget(),
            ] : null,
            'href' => '/app/work-folders/' . (string) $folder->getId(),
            'created_at' => new DateTimeResource($folder->getCreatedAt()),
            'updated_at' => new DateTimeResource($folder->getUpdatedAt()),
            'workspace' => $folder->getWorkspace()->getId(),
            'owner' => $folder->getOwner()
                ? new UserResource($folder->getOwner())
                : null,
        ];

        if ($this->stats !== null) {
            $data['stats'] = [
                'children_count' => (int) ($this->stats['children_count'] ?? 0),
                'open_tasks_count' => (int) ($this->stats['open_tasks_count'] ?? 0),
                'memory_count' => (int) ($this->stats['memory_count'] ?? 0),
                'links_count' => (int) ($this->stats['links_count'] ?? 0),
                'contacts_count' => (int) ($this->stats['contacts_count'] ?? 0),
                'last_activity_at' => new DateTimeResource($this->stats['last_activity_at'] ?? null),
            ];
        }

        $data += $this->resourceAccessEnvelope($folder);

        return $data;
    }

    private function typeLabel(WorkFolderEntity $folder): string
    {
        if ($folder->getParent()?->getType() === WorkFolderType::PROJECT) {
            return p__('input-value', 'Subfolder');
        }

        return match ($folder->getType()) {
            WorkFolderType::CLIENT => p__('input-value', 'Client folder'),
            WorkFolderType::PROJECT => p__('input-value', 'Project folder'),
            WorkFolderType::TEAM => $folder->getWorkspace()->getTeamLabels()['singular'] ?? p__('input-value', 'Team'),
        };
    }

    private function statusLabel(WorkFolderStatus $status): string
    {
        return match ($status) {
            WorkFolderStatus::ACTIVE => p__('input-value', 'Active'),
            WorkFolderStatus::ARCHIVED => p__('input-value', 'In archive'),
        };
    }
}
