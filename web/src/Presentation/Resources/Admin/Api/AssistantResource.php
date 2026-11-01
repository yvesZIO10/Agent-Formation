<?php

declare(strict_types=1);

namespace Presentation\Resources\Admin\Api;

use Assistant\Domain\Entities\AssistantEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\Api\Traits\TwigResource;
use Presentation\Resources\DateTimeResource;

class AssistantResource implements JsonSerializable
{
    use TwigResource;

    public function __construct(
        private AssistantEntity $assistant,
        private array $extend = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'object' => 'assistant',
            'id' => $this->assistant->getId(),
            'name' => $this->assistant->getName(),
            'expertise' => $this->assistant->getExpertise(),
            'description' => $this->assistant->getDescription(),
            'instructions' => $this->assistant->getInstructions(),
            'avatar' => $this->assistant->getAvatar(),
            'model' => $this->assistant->getModel(),
            'category' => $this->category(),
            'status' => $this->assistant->getStatus(),
            'created_at' => new DateTimeResource(
                $this->assistant->getCreatedAt()
            ),
            'updated_at' => new DateTimeResource(
                $this->assistant->getUpdatedAt()
            ),
            'dataset' => $this->dataset(),
            'user' => $this->user(),
            'workspace' => $this->workspace(),
            'visibility' => $this->assistant->getVisibility(),
        ];
    }

    private function category(): ?CategoryResource
    {
        $category = $this->assistant->getCategory();
        return $category ? new CategoryResource($category) : null;
    }

    /** @return list<FileUnitResource|LinkUnitResource> */
    private function dataset(): array
    {
        if (!in_array('dataset', $this->extend, true)) {
            return [];
        }

        $dataset = [];
        foreach ($this->assistant->getDataset() as $unit) {
            if ($unit instanceof FileUnitEntity) {
                $dataset[] = new FileUnitResource($unit);
            } elseif ($unit instanceof LinkUnitEntity) {
                $dataset[] = new LinkUnitResource($unit);
            }
        }

        return $dataset;
    }

    private function user(): mixed
    {
        $user = $this->assistant->getUser();
        if (!$user) {
            return null;
        }

        return in_array('user', $this->extend, true)
            ? new UserResource($user)
            : $user->getId();
    }

    private function workspace(): mixed
    {
        $workspace = $this->assistant->getWorkspace();
        if (!$workspace) {
            return null;
        }

        return in_array('workspace', $this->extend, true)
            ? new WorkspaceResource($workspace)
            : $workspace->getId();
    }
}
