<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use JsonSerializable;
use Override;

/** The preferences of a user. */
class Preferences implements JsonSerializable
{
    /**
     * Whether the user consented to receiving news and offers. Consent is
     * given, not assumed.
     */
    public readonly bool $marketing;

    /**
     * Keys that were present in the input: only these are carried over by
     * mergeWith(), so that a partial update leaves the others alone.
     *
     * @var array<string>
     */
    private readonly array $defined;

    /** @param array{marketing?: bool}|null $data */
    public function __construct(?array $data = null)
    {
        $data = $data ?? [];

        $this->marketing = (bool) ($data['marketing'] ?? false);

        $this->defined = array_values(array_intersect(['marketing'], array_keys($data)));
    }

    /** @return array{marketing: bool} */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['marketing' => $this->marketing];
    }

    /** Applies $preferences on top of this set, taking only the keys it carried. */
    public function mergeWith(Preferences $preferences): static
    {
        return new static(array_merge(
            $this->jsonSerialize(),
            array_intersect_key($preferences->jsonSerialize(), array_flip($preferences->defined)),
        ));
    }
}
