<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects\PlanConfig;

use JsonSerializable;
use Override;

/**
 * Which connectors a plan's workspaces may use.
 *
 * Whether connectors are offered at all is the "connectors" entry in the
 * plan's tools. This decides which ones: the catalogue entries allowed, and
 * how many servers a workspace may add by URL -- the only kind that is
 * capped, since catalogue connectors are curated.
 */
class ConnectorsConfig implements JsonSerializable
{
    /**
     * @param null|array<string> $catalogue Slugs of the catalogue
     *  connectors allowed; null allows every one the administrator has
     *  switched on, as a null assistant list allows every assistant.
     * @param null|int $customCap How many servers a workspace may add by
     *  URL: null is unlimited, zero none at all.
     */
    public function __construct(
        public readonly ?array $catalogue = null,
        public readonly ?int $customCap = null,
    ) {
    }

    /**
     * @param array<array-key,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $catalogue = isset($data['catalogue']) && is_array($data['catalogue'])
            ? array_values(array_unique(array_filter(
                $data['catalogue'],
                fn($slug) => is_string($slug) && $slug !== ''
            )))
            : null;

        $cap = $data['custom_cap'] ?? null;

        return new self(
            $catalogue,
            is_numeric($cap) && (int) $cap >= 0 ? (int) $cap : null
        );
    }

    public function allowsCatalogue(string $slug): bool
    {
        return $this->catalogue === null || in_array($slug, $this->catalogue, true);
    }

    /** Whether workspaces may add servers by URL at all. */
    public function allowsCustom(): bool
    {
        return $this->customCap !== 0;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'catalogue' => $this->catalogue,
            'custom_cap' => $this->customCap,
        ];
    }
}
