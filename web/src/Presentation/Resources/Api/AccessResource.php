<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Access\Domain\Entities\ResourceAccessGrantEntity;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecision;
use Access\Domain\Services\AccessResourceDescriptor;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Application\Services\ResourcePublisherRegistry;
use Access\Domain\ValueObjects\PrincipalType;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use JsonSerializable;
use Override;
use User\Domain\Entities\UserEntity;
use User\Domain\Repositories\UserRepositoryInterface;

final class AccessResource implements JsonSerializable
{
    private AccessVocabulary $vocabulary;

    public function __construct(
        private AccessResourceDescriptor $descriptor,
        private AccessDecision $decision,
        private ResourceAccessGrantRepositoryInterface $grants,
        private UserRepositoryInterface $users,
        private ?ResourcePublisherRegistry $publishers = null,
        ?AccessVocabulary $vocabulary = null,
        private bool $communityEnabled = false,
    ) {
        $this->vocabulary = $vocabulary ?? new AccessVocabulary();
    }

    #[Override]
    public function jsonSerialize(): array
    {
        $data = [
            'object' => 'resource_access',
            'resource_type' => strtoupper($this->descriptor->type->value),
            'resource_id' => (string) $this->descriptor->id,
            'owner' => $this->descriptor->owner
                ? new UserResource($this->descriptor->owner)
                : null,
            'access' => $this->decision,
            'publication' => $this->publication(),
            'community' => $this->community(),
            'available_roles' => [
                'workspace' => array_values(array_filter([
                    'VIEWER',
                    $this->descriptor->supportsComments ? 'COMMENTER' : null,
                    'EDITOR',
                ])),
                'member' => array_values(array_filter([
                    'VIEWER',
                    $this->descriptor->supportsComments ? 'COMMENTER' : null,
                    'EDITOR',
                    'MANAGER',
                ])),
            ],
            // Same rights, named for what this particular thing is.
            'vocabulary' => $this->vocabulary->forResourceType($this->descriptor->type),
        ];
        if (($noun = AccessVocabulary::nounFor($this->descriptor->resource)) !== null) {
            $data['vocabulary']['noun'] = $noun;
        }
        if (
            method_exists($this->descriptor->resource, 'getDeletedAt')
            && method_exists($this->descriptor->resource, 'getPurgeAt')
        ) {
            $data['trash'] = [
                'deleted_at' => $this->descriptor->resource->getDeletedAt()?->getTimestamp(),
                'purge_at' => $this->descriptor->resource->getPurgeAt()?->getTimestamp(),
            ];
        }

        if (!$this->decision->grants(AccessCapability::SHARE)) {
            return $data;
        }

        $workspaceRole = null;
        $members = [];
        foreach ($this->grants->ofResource($this->descriptor->type, $this->descriptor->id) as $grant) {
            if ($grant->getOriginKey() !== ResourceAccessGrantEntity::DIRECT_ORIGIN) {
                continue;
            }
            if ($grant->getPrincipalType() === PrincipalType::WORKSPACE) {
                $workspaceRole = strtoupper($grant->getRole()->value);
                continue;
            }

            try {
                $member = $this->users->ofId($grant->getPrincipalId());
            } catch (\Throwable) {
                continue;
            }
            $members[] = [
                'user' => $this->memberData($member),
                'role' => strtoupper($grant->getRole()->value),
            ];
        }

        $workspaceMembers = [];
        if ($this->descriptor->workspace !== null) {
            $workspace = $this->descriptor->workspace;
            $workspaceMembers[(string) $workspace->getOwner()->getId()] = $this->memberData(
                $workspace->getOwner(),
            );
            foreach ($workspace->getUsers() as $member) {
                $workspaceMembers[(string) $member->getId()] = $this->memberData($member);
            }
            uasort(
                $workspaceMembers,
                static fn (array $left, array $right): int => strcasecmp(
                    $left['name'] ?: $left['email'],
                    $right['name'] ?: $right['email'],
                ),
            );
        }

        $data['grants'] = [
            'workspace' => $workspaceRole === null ? null : ['role' => $workspaceRole],
            'members' => $members,
        ];
        $data['workspace_members'] = array_values($workspaceMembers);

        return $data;
    }

    /**
     * `supported` is what lets the interface leave the public-link section out
     * entirely for a folder or an assistant, instead of showing a switch that
     * cannot do anything.
     *
     * @return array{state:string,supported:bool,enabled:bool,path:null|string,expires_at:null|int}
     */
    private function publication(): array
    {
        $type = $this->descriptor->type;
        $publication = $this->publishers?->current($type, $this->descriptor->resource);

        return [
            'state' => strtoupper($this->decision->publication->value),
            'supported' => $this->publishers?->supports($type) ?? false,
            'enabled' => $publication?->enabled ?? false,
            'path' => $publication?->path,
            'expires_at' => $publication?->expiresAt?->getTimestamp(),
        ];
    }

    /**
     * The community feed (V5) lists images and videos only, and only while the
     * feature is switched on. `enabled` is reported even when the switch is
     * off, so a still-listed item keeps saying so and can be withdrawn.
     *
     * @return array{supported:bool,enabled:bool}
     */
    private function community(): array
    {
        $resource = $this->descriptor->resource;
        $eligible = $resource instanceof ImageEntity || $resource instanceof VideoEntity;

        return [
            'supported' => $eligible && $this->communityEnabled,
            'enabled' => $eligible && $resource->isSharedToCommunity(),
        ];
    }

    /**
     * No picture: the panel draws the member's initials. A Gravatar from the
     * member's id (as before 23/10) never existed and, transparent, hid them.
     *
     * @return array{id:string,first_name:string,last_name:string,name:string,email:?string,avatar:null}
     */
    private function memberData(UserEntity $member): array
    {
        $firstName = trim($member->getFirstName()->value);
        $lastName = trim($member->getLastName()->value);
        $email = $member->getEmail()?->value;

        return [
            'id' => (string) $member->getId(),
            'first_name' => $firstName,
            'last_name' => $lastName,
            'name' => trim($firstName . ' ' . $lastName),
            'email' => $email,
            'avatar' => null,
        ];
    }
}
