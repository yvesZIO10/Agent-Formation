<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Translation;

/**
 * One string on its way to the model.
 */
class TranslationRequest
{
    /**
     * @param string $id Opaque key used to match the answer back
     * @param string $original The source string
     * @param string|null $plural The English plural, for n__() entries
     * @param string|null $context msgctxt, a disambiguation hint
     * @param string[] $forms Description of each plural slot to fill
     */
    public function __construct(
        public readonly string $id,
        public readonly string $original,
        public readonly ?string $plural = null,
        public readonly ?string $context = null,
        public readonly array $forms = [],
    ) {}

    public function isPlural(): bool
    {
        return $this->plural !== null;
    }

    /**
     * @return array<string,mixed>
     */
    public function toPayload(): array
    {
        $payload = ['id' => $this->id, 'text' => $this->original];

        if ($this->context !== null) {
            $payload['used_as'] = $this->context;
        }

        if ($this->isPlural()) {
            $payload['plural_text'] = $this->plural;
            $payload['plural_forms'] = $this->forms;
        }

        return $payload;
    }
}
