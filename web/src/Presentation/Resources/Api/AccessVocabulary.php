<?php

declare(strict_types=1);

namespace Presentation\Resources\Api;

use Access\Domain\ValueObjects\ResourceType;

/**
 * How a resource's access is named to the person granting it.
 *
 * The permission model is one model — VIEWER, COMMENTER, EDITOR, MANAGER — but
 * "Reader" says nothing about an assistant, which is run rather than read, and
 * "Editor" says nothing about a folder, whose point is what you put inside it.
 * The rights are identical; only the words change, and they change here rather
 * than in the access domain, which has no business knowing how a screen speaks.
 */
final class AccessVocabulary
{
    /**
     * Families of resources that are granted for the same reason. Types absent
     * from this map fall back to the document wording, which is the one the
     * roles were named after.
     */
    private const RESOURCE_GROUPS = [
        'container' => [ResourceType::WORK_FOLDER],
        'tool' => [ResourceType::ASSISTANT, ResourceType::PRESET, ResourceType::VOICE],
        'material' => [ResourceType::DATA_UNIT, ResourceType::SOURCE],
        'project' => [ResourceType::VISUAL_STUDIO_PROJECT],
    ];

    /** @return array{noun:string,roles:array<string,array{label:string,hint:string}>} */
    public function forResourceType(ResourceType $type): array
    {
        return match ($this->groupFor($type)) {
            'container' => $this->containerVocabulary(),
            'tool' => $this->toolVocabulary(),
            'material' => $this->materialVocabulary(),
            // A Visual Studio project cannot be run without editing it, so its
            // viewer really only looks: naming it "Utiliser" would promise
            // something the permission model refuses.
            'project' => $this->projectVocabulary(),
            default => $this->documentVocabulary(),
        };
    }

    /**
     * The Library's items share one resource type; their noun follows what they are
     * (r21): a conversation was « ce document ». Null keeps the family's noun.
     */
    public static function nounFor(object $resource): ?string
    {
        return match (true) {
            $resource instanceof \Ai\Domain\Entities\ConversationEntity => __('this conversation'),
            $resource instanceof \Ai\Domain\Entities\ImageEntity => __('this image'),
            $resource instanceof \Ai\Domain\Entities\VideoEntity => __('this video'),
            $resource instanceof \Ai\Domain\Entities\CompositionEntity => __('this music'),
            $resource instanceof \Ai\Domain\Entities\SpeechEntity => __('this voice-over'),
            $resource instanceof \Ai\Domain\Entities\TranscriptionEntity => __('this meeting'),
            default => null,
        };
    }

    private function groupFor(ResourceType $type): string
    {
        foreach (self::RESOURCE_GROUPS as $family => $types) {
            if (in_array($type, $types, true)) {
                return $family;
            }
        }

        return 'document';
    }

    /** @return array{noun:string,roles:array<string,array{label:string,hint:string}>} */
    private function containerVocabulary(): array
    {
        return [
            'noun' => __('this folder'),
            'roles' => [
                'VIEWER' => [
                    'label' => p__('access-role', 'View'),
                    'hint' => __('Sees the folder and its contents, without adding anything.'),
                ],
                'COMMENTER' => [
                    'label' => p__('access-role', 'Comment'),
                    'hint' => __('Can comment on the contents, without editing them.'),
                ],
                'EDITOR' => [
                    'label' => p__('access-role', 'Contribute'),
                    'hint' => __('Adds and edits the folder’s contents.'),
                ],
                'MANAGER' => [
                    'label' => p__('access-role', 'Manage'),
                    'hint' => __('Contributes, and decides who else has access.'),
                ],
            ],
        ];
    }

    /** @return array{noun:string,roles:array<string,array{label:string,hint:string}>} */
    private function toolVocabulary(): array
    {
        return [
            'noun' => __('this item'),
            'roles' => [
                'VIEWER' => [
                    'label' => p__('access-role', 'Use'),
                    'hint' => __('Can use it, without being able to change it.'),
                ],
                'COMMENTER' => [
                    'label' => p__('access-role', 'Comment'),
                    'hint' => __('Can comment, without editing.'),
                ],
                'EDITOR' => [
                    'label' => p__('access-role', 'Edit'),
                    'hint' => __('Can use it and change its configuration.'),
                ],
                'MANAGER' => [
                    'label' => p__('access-role', 'Manage'),
                    'hint' => __('Edits, and decides who else has access.'),
                ],
            ],
        ];
    }

    /** @return array{noun:string,roles:array<string,array{label:string,hint:string}>} */
    private function materialVocabulary(): array
    {
        return [
            'noun' => __('this source'),
            'roles' => [
                'VIEWER' => [
                    'label' => p__('access-role', 'View'),
                    'hint' => __('Can read the source and use it as context.'),
                ],
                'COMMENTER' => [
                    'label' => p__('access-role', 'Comment'),
                    'hint' => __('Can comment, without editing.'),
                ],
                'EDITOR' => [
                    'label' => p__('access-role', 'Edit'),
                    'hint' => __('Can replace or correct the source.'),
                ],
                'MANAGER' => [
                    'label' => p__('access-role', 'Manage'),
                    'hint' => __('Edits, and decides who else has access.'),
                ],
            ],
        ];
    }

    /** @return array{noun:string,roles:array<string,array{label:string,hint:string}>} */
    private function projectVocabulary(): array
    {
        return [
            'noun' => __('this project'),
            'roles' => [
                'VIEWER' => [
                    'label' => p__('access-role', 'View'),
                    'hint' => __('Sees the project and its renders, without rerunning them.'),
                ],
                'COMMENTER' => [
                    'label' => p__('access-role', 'Comment'),
                    'hint' => __('Can comment, without editing.'),
                ],
                'EDITOR' => [
                    'label' => p__('access-role', 'Edit'),
                    'hint' => __('Edits the project and starts renders.'),
                ],
                'MANAGER' => [
                    'label' => p__('access-role', 'Manage'),
                    'hint' => __('Edits, and decides who else has access.'),
                ],
            ],
        ];
    }

    /** @return array{noun:string,roles:array<string,array{label:string,hint:string}>} */
    private function documentVocabulary(): array
    {
        return [
            'noun' => __('this document'),
            'roles' => [
                'VIEWER' => [
                    'label' => p__('access-role', 'Read'),
                    'hint' => __('Can read, without changing anything.'),
                ],
                'COMMENTER' => [
                    'label' => p__('access-role', 'Comment'),
                    'hint' => __('Can leave comments, without editing the content.'),
                ],
                'EDITOR' => [
                    'label' => p__('access-role', 'Edit'),
                    'hint' => __('Can edit the content.'),
                ],
                'MANAGER' => [
                    'label' => p__('access-role', 'Manage'),
                    'hint' => __('Edits, and decides who else has access.'),
                ],
            ],
        ];
    }
}
