<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\ClientPresentations;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use ClientPresentation\Domain\Entities\ClientPresentationEntity;
use ClientPresentation\Domain\Exceptions\ClientPresentationNotFoundException;
use ClientPresentation\Domain\Repositories\ClientPresentationCommentRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRecipientRepositoryInterface;
use ClientPresentation\Domain\Repositories\ClientPresentationRepositoryInterface;
use DateTimeImmutable;
use Presentation\Exceptions\NotFoundException;
use Presentation\Exceptions\HttpException;
use Easy\Http\Message\StatusCode;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Resources\Api\ClientPresentationCommentResource;
use Presentation\Resources\Api\ClientPresentationRecipientResource;
use Presentation\Resources\Api\ClientPresentationResource;
use Presentation\Validation\ValidationException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\ValueObjects\SortDirection;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role as PlatformRole;
use Workspace\Domain\Entities\WorkspaceEntity;

#[\Easy\Router\Attributes\Path('/presentations')]
abstract class ClientPresentationsApi extends Api
{
    private const LIST_STYLES = ['ordered', 'unordered', 'checklist'];

    protected function findPresentation(
        ClientPresentationRepositoryInterface $presentations,
        string $id,
        WorkspaceEntity $workspace,
        UserEntity $user,
        AccessCapability $capability = AccessCapability::READ,
    ): ClientPresentationEntity {
        try {
            $presentation = $presentations->ofId(new Id($id));
        } catch (ClientPresentationNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        if (AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            if (
                $user->getRole() !== PlatformRole::ADMIN
                && !$presentation->getWorkspace()->getId()->equals($workspace->getId())
            ) {
                throw new NotFoundException();
            }
            /** @var AccessDecisionService|null $access */
            $access = \Application::make(AccessDecisionService::class);
            if ($access === null) {
                throw new NotFoundException();
            }
            $decision = $access->decide($user, $presentation, requestedCapability: $capability);
            if (!$decision->grants($capability)) {
                if (!$decision->grants(AccessCapability::READ)) {
                    throw new NotFoundException();
                }
                throw new HttpException(statusCode: StatusCode::FORBIDDEN);
            }
        } elseif (
            $user->getRole() !== PlatformRole::ADMIN
            && (!$presentation->getWorkspace()->getId()->equals($workspace->getId())
                || !$presentation->getUser()->getId()->equals($user->getId()))
        ) {
            throw new NotFoundException();
        }

        return $presentation;
    }

    protected function resource(
        ClientPresentationEntity $presentation,
        ClientPresentationCommentRepositoryInterface $comments,
        ClientPresentationRecipientRepositoryInterface $recipients
    ): ClientPresentationResource {
        $commentResources = [];
        foreach ($comments->filterByPresentation($presentation)->sortByCreated(SortDirection::DESC) as $comment) {
            $commentResources[] = (new ClientPresentationCommentResource($comment))->jsonSerialize();
        }

        $recipientResources = [];
        foreach ($recipients->filterByPresentation($presentation) as $recipient) {
            $recipientResources[] = (new ClientPresentationRecipientResource($recipient))->jsonSerialize();
        }

        return new ClientPresentationResource($presentation, $commentResources, $recipientResources);
    }

    protected function normalizeContent(mixed $value): array
    {
        if (!is_array($value) && !is_object($value)) {
            return [
                'time' => (int) floor(microtime(true) * 1000),
                'blocks' => [],
                'version' => '2.0.0',
            ];
        }

        $content = json_decode(json_encode($value), true) ?: [];
        $blocks = [];
        if (is_array($content['blocks'] ?? null)) {
            foreach ($content['blocks'] as $block) {
                if (is_array($block)) {
                    $blocks[] = $this->normalizeBlock($block);
                }
            }
        }

        return [
            'time' => (int) ($content['time'] ?? floor(microtime(true) * 1000)),
            'blocks' => $blocks,
            'version' => (string) ($content['version'] ?? '2.0.0'),
        ];
    }

    private function normalizeBlock(array $block): array
    {
        $type = (string) ($block['type'] ?? '');
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];

        if ($type === 'checklist') {
            $block['type'] = 'list';
            $block['data'] = [
                'style' => 'checklist',
                'meta' => $this->emptyObject(),
                'items' => $this->normalizeListItems($data['items'] ?? [], 'checklist'),
            ];

            return $block;
        }

        if ($type === 'list') {
            $style = $this->normalizeListStyle($data['style'] ?? null);
            $block['data'] = [
                'style' => $style,
                'meta' => $this->normalizeListMeta($data['meta'] ?? [], $style),
                'items' => $this->normalizeListItems($data['items'] ?? [], $style),
            ];
        }

        return $block;
    }

    private function normalizeListStyle(mixed $style): string
    {
        $value = trim((string) ($style ?? ''));

        return in_array($value, self::LIST_STYLES, true) ? $value : 'unordered';
    }

    private function normalizeListMeta(mixed $meta, string $style): array|\stdClass
    {
        $normalized = $this->associativeArray($meta);

        if ($style !== 'ordered') {
            return $normalized === [] ? $this->emptyObject() : $normalized;
        }

        $start = isset($normalized['start']) && is_numeric($normalized['start'])
            ? max(1, (int) $normalized['start'])
            : 1;
        $counterType = isset($normalized['counterType']) && is_string($normalized['counterType']) && trim($normalized['counterType']) !== ''
            ? trim($normalized['counterType'])
            : 'numeric';

        return [
            'start' => $start,
            'counterType' => $counterType,
        ];
    }

    private function normalizeListItems(mixed $items, string $style): array
    {
        if (!is_array($items)) {
            return [];
        }

        $normalized = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $normalized[] = [
                    'content' => (string) ($item['content'] ?? $item['text'] ?? ''),
                    'meta' => $this->normalizeListItemMeta($item, $style),
                    'items' => $this->normalizeListItems($item['items'] ?? [], $style),
                ];

                continue;
            }

            $normalized[] = [
                'content' => (string) ($item ?? ''),
                'meta' => $this->normalizeListItemMeta([], $style),
                'items' => [],
            ];
        }

        return $normalized;
    }

    private function normalizeListItemMeta(array $item, string $style): array|\stdClass
    {
        $meta = $this->associativeArray($item['meta'] ?? []);

        if ($style === 'checklist') {
            $meta['checked'] = (bool) ($item['checked'] ?? $meta['checked'] ?? false);
        }

        return $meta === [] ? $this->emptyObject() : $meta;
    }

    private function emptyObject(): \stdClass
    {
        return new \stdClass();
    }

    private function associativeArray(mixed $value): array
    {
        if (!is_array($value) || array_is_list($value)) {
            return [];
        }

        return $value;
    }

    protected function mergeMetadata(ClientPresentationEntity $presentation, array $patch): array
    {
        $metadata = $presentation->getMetadata();
        foreach ($patch as $key => $value) {
            if (is_array($value) && is_array($metadata[$key] ?? null)) {
                $metadata[$key] = array_replace_recursive($metadata[$key], $value);
            } else {
                $metadata[$key] = $value;
            }
        }

        $presentation->setMetadata($metadata);
        return $metadata;
    }

    protected function shareMetadataFromPayload(ClientPresentationEntity $presentation, object $payload): array
    {
        $share = $presentation->getMetadata()['share'] ?? [];
        $share = is_array($share) ? $share : [];

        $password = property_exists($payload, 'password') ? trim((string) $payload->password) : '';
        $passwordEnabled = property_exists($payload, 'password_enabled')
            ? (bool) $payload->password_enabled
            : !empty($share['password_hash']);

        if ($passwordEnabled && empty($share['password_hash']) && $password === '') {
            throw new ValidationException(
                __('A password is required to protect the presentation.'),
                'password'
            );
        }

        if (property_exists($payload, 'password_enabled') && !$passwordEnabled) {
            unset($share['password_hash']);
        }

        if ($password !== '') {
            $share['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }

        if (property_exists($payload, 'branding_title')) {
            $share['branding_title'] = trim((string) $payload->branding_title);
        }

        if (property_exists($payload, 'branding_note')) {
            $share['branding_note'] = trim((string) $payload->branding_note);
        }

        return $share;
    }

    protected function recordPublishedVersion(ClientPresentationEntity $presentation): void
    {
        $metadata = $presentation->getMetadata();
        $versions = is_array($metadata['published_versions'] ?? null)
            ? $metadata['published_versions']
            : [];

        array_unshift($versions, [
            'published_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'title' => $presentation->getTitle(),
            'blocks' => count($presentation->getContent()['blocks'] ?? []),
            'review_status' => $presentation->getReviewStatus(),
            'content' => $this->normalizeContent($presentation->getContent()),
        ]);

        $metadata['published_versions'] = array_slice($versions, 0, 12);
        $presentation->setMetadata($metadata);
    }

    protected function filename(string $title, string $extension): string
    {
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', trim($title)));
        $slug = trim($slug, '-') ?: 'presentation-client';

        return $slug . '.' . $extension;
    }
}
