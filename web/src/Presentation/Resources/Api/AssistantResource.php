<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Assistant\Domain\Entities\AssistantEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use JsonSerializable;
use Override;
use Presentation\Resources\DateTimeResource;

class AssistantResource implements JsonSerializable
{
    use Traits\TwigResource;
    use Traits\SerializesResourceAccess;

    public function __construct(
        private AssistantEntity $assistant,
        private ?SubscriptionEntity $subscription = null,
        private array $extend = [],
    ) {
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $res = $this->assistant;

        $dataset = [];

        if (in_array('dataset', $this->extend)) {
            foreach ($res->getDataset() as $unit) {
                match (true) {
                    $unit instanceof FileUnitEntity => $dataset[] = new FileUnitResource($unit),
                    $unit instanceof LinkUnitEntity => $dataset[] = new LinkUnitResource($unit),
                    default => $dataset = [],
                };
            }
        }

        $data = [
            'object' => 'assistant',
            'id' => $res->getId(),
            'name' => $res->getName(),
            'expertise' => $res->getExpertise(),
            'description' => $res->getDescription(),
            'avatar' => $res->getAvatar(),
            'model' => $res->getModel(),
            'category' => $res->getCategory()
                ? new CategoryResource($res->getCategory())
                : null,
            'dataset' => $dataset,
            'created_at' => new DateTimeResource($res->getCreatedAt()),
            'updated_at' => new DateTimeResource($res->getUpdatedAt()),
            'visibility' => $res->getVisibility(),
            'author' => $res->getUser()
                ? new AuthorResource($res->getUser())
                : null,
            'granted' => false,
            // The chat says « Knowledge available » only when this assistant may search it (audit AX Brain 02/10).
            'reads_workspace_knowledge' => self::readsWorkspaceKnowledge($res->getAllowedTools()),
        ];

        if (in_array('instructions', $this->extend)) {
            $data['instructions'] = $res->getInstructions();
        }

        if ($this->subscription) {
            $config = $this->subscription->getPlan()->getConfig();
            $workspace = $this->assistant->getWorkspace();
            $isWorkspaceCustom = $this->assistant->getUser() !== null
                && $workspace !== null
                && $workspace->getId()->equals(
                    $this->subscription->getWorkspace()->getId()
                );

            $data['granted'] = $isWorkspaceCustom
                ? $config->chat->isEnabled && $config->chat->cap !== 0
                : is_null($config->assistants) || in_array(
                    (string) $this->assistant->getId(),
                    $config->assistants,
                    true
                );
        }

        $data += $this->resourceAccessEnvelope($res);

        return $data;
    }

    /** @param null|array<int,string> $allowed the assistant's tools or capabilities; null is « all ». */
    public static function readsWorkspaceKnowledge(?array $allowed): bool
    {
        if ($allowed === null) {
            return true;
        }
        $keys = (new \Ai\Infrastructure\Services\Tools\CapabilityRegistry())->toolKeysFor($allowed) ?? [];

        return in_array('search_workspace_knowledge', [...array_values($keys), ...$allowed], true);
    }
}
