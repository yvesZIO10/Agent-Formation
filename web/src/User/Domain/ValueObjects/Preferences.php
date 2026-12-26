<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use JsonSerializable;
use Override;

/** The preferences of a user. */
class Preferences implements JsonSerializable
{
    public const ALLOWED_THEMES = ['system', 'light', 'dark'];
    public const ALLOWED_CREATION_MODES = ['tutorial', 'capsule', 'webinar', 'course'];

    /**
     * Whether the user consented to receiving news and offers. Consent is
     * given, not assumed.
     */
    public readonly bool $marketing;

    /** Preferred UI theme ('system' | 'light' | 'dark' | null). */
    public readonly ?string $theme;

    /** Default studio creation mode ('tutorial' | 'capsule' | 'webinar' | null). */
    public readonly ?string $defaultCreationMode;

    /** Whether the agent writes by e-mail when a work ends while the user is away (AgentAlerts). */
    public readonly bool $agentEmails;

    /**
     * Keys that were present in the input: only these are carried over by
     * mergeWith(), so that a partial update leaves the others alone.
     *
     * @var array<string>
     */
    private readonly array $defined;

    /** @param array<string,mixed>|null $data Stored JSON or request input: every key is checked below. */
    public function __construct(?array $data = null)
    {
        $data = $data ?? [];

        $this->marketing = (bool) ($data['marketing'] ?? false);

        $rawTheme = isset($data['theme']) && is_string($data['theme'])
            ? strtolower(trim($data['theme']))
            : null;
        $this->theme = $rawTheme !== null && in_array($rawTheme, self::ALLOWED_THEMES, true)
            ? $rawTheme
            : null;

        $rawMode = isset($data['default_creation_mode']) && is_string($data['default_creation_mode'])
            ? strtolower(trim($data['default_creation_mode']))
            : null;
        $this->defaultCreationMode = $rawMode !== null && in_array($rawMode, self::ALLOWED_CREATION_MODES, true)
            ? $rawMode
            : null;

        $this->agentEmails = (bool) ($data['agent_emails'] ?? true);

        $this->defined = array_values(array_intersect(
            ['marketing', 'theme', 'default_creation_mode', 'agent_emails'],
            array_keys($data),
        ));
    }

    /** @return array{marketing: bool, agent_emails: bool, theme?: string, default_creation_mode?: string} */
    #[Override]
    public function jsonSerialize(): array
    {
        $out = ['marketing' => $this->marketing, 'agent_emails' => $this->agentEmails];
        if ($this->theme !== null) {
            $out['theme'] = $this->theme;
        }
        if ($this->defaultCreationMode !== null) {
            $out['default_creation_mode'] = $this->defaultCreationMode;
        }
        return $out;
    }

    /** Applies $preferences on top of this set, taking only the keys it carried. */
    public function mergeWith(Preferences $preferences): static
    {
        $base = [
            'marketing' => $this->marketing,
            'theme' => $this->theme,
            'default_creation_mode' => $this->defaultCreationMode,
            'agent_emails' => $this->agentEmails,
        ];
        $incoming = [
            'marketing' => $preferences->marketing,
            'theme' => $preferences->theme,
            'default_creation_mode' => $preferences->defaultCreationMode,
            'agent_emails' => $preferences->agentEmails,
        ];

        return new static(array_merge(
            $base,
            array_intersect_key($incoming, array_flip($preferences->defined)),
        ));
    }
}
