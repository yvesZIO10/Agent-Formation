<?php

declare(strict_types=1);

namespace Workspace\Application\Commands;

use Billing\Domain\ValueObjects\CreditCount;
use SensitiveParameter;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\CommandBus\Attributes\Handler;
use Workspace\Application\CommandHandlers\UpdateWorkspaceCommandHandler;
use Workspace\Domain\ValueObjects\Address;
use Workspace\Domain\ValueObjects\ApiKeyChange;
use Workspace\Domain\ValueObjects\Name;
use Workspace\Domain\ValueObjects\WorkspaceKind;

#[Handler(UpdateWorkspaceCommandHandler::class)]
class UpdateWorkspaceCommand
{
    public Id $id;
    public ?Name $name = null;
    public ?Id $ownerId = null;
    public ?Address $address = null;
    public ?ApiKeyChange $openaiApiKeyChange = null;
    public ?ApiKeyChange $anthropicApiKeyChange = null;
    public ?CreditCount $creditCount = null;
    public ?WorkspaceKind $kind = null;
    /** @var null|array{singular:?string,plural:?string} what the workspace calls its teams */
    public ?array $teamLabels = null;

    public function __construct(string $id)
    {
        $this->id = new Id($id);
    }

    public function setName(string $name): void
    {
        $this->name = new Name($name);
    }

    public function setOwnerId(string $ownerId): void
    {
        $this->ownerId = new Id($ownerId);
    }

    public function setAddress(array $address): void
    {
        $this->address = new Address($address);
    }

    public function replaceOpenaiApiKey(#[SensitiveParameter] string $key): void
    {
        $this->openaiApiKeyChange = ApiKeyChange::replace($key);
    }

    public function deleteOpenaiApiKey(): void
    {
        $this->openaiApiKeyChange = ApiKeyChange::delete();
    }

    public function replaceAnthropicApiKey(#[SensitiveParameter] string $key): void
    {
        $this->anthropicApiKeyChange = ApiKeyChange::replace($key);
    }

    public function deleteAnthropicApiKey(): void
    {
        $this->anthropicApiKeyChange = ApiKeyChange::delete();
    }

    public function setCreditCount(null|int|float $count): void
    {
        $this->creditCount = new CreditCount($count);
    }

    public function setTeamLabels(?string $singular, ?string $plural): void
    {
        $this->teamLabels = ['singular' => $singular, 'plural' => $plural];
    }

    public function setKind(string $kind): void
    {
        $this->kind = WorkspaceKind::from($kind);
    }
}
