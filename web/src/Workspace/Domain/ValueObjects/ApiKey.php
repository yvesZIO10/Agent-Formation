<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use SensitiveParameter;

/**
 * Persisted BYOK envelope.
 *
 * The legacy plaintext column remains mapped only for the bounded KEY-401
 * migration. New application writes must use {@see self::encrypted()}.
 */
#[ORM\Embeddable]
final class ApiKey implements JsonSerializable
{
    #[ORM\Column(
        type: Types::STRING,
        name: 'api_key',
        nullable: true,
        unique: false,
    )]
    private ?string $legacyPlaintext;

    #[ORM\Column(type: Types::TEXT, name: 'api_key_ciphertext', nullable: true)]
    private ?string $ciphertext;

    #[ORM\Column(type: Types::STRING, name: 'api_key_nonce', nullable: true)]
    private ?string $nonce;

    #[ORM\Column(type: Types::TEXT, name: 'api_key_wrapped_dek', nullable: true)]
    private ?string $wrappedDek;

    #[ORM\Column(
        type: Types::STRING,
        name: 'api_key_wrapped_dek_nonce',
        nullable: true,
    )]
    private ?string $wrappedDekNonce;

    #[ORM\Column(type: Types::INTEGER, name: 'api_key_version', nullable: true)]
    private ?int $version;

    #[ORM\Column(
        type: Types::STRING,
        name: 'api_key_fingerprint',
        length: 64,
        nullable: true,
    )]
    private ?string $fingerprint;

    public function __construct()
    {
        $this->legacyPlaintext = null;
        $this->ciphertext = null;
        $this->nonce = null;
        $this->wrappedDek = null;
        $this->wrappedDekNonce = null;
        $this->version = null;
        $this->fingerprint = null;
    }

    /** Transitional factory for migration verification and tests only. */
    public static function legacyForMigration(
        #[SensitiveParameter] string $legacyPlaintext,
    ): self {
        $key = new self();
        $key->legacyPlaintext = $legacyPlaintext;

        return $key;
    }

    public static function encrypted(
        string $ciphertext,
        string $nonce,
        string $wrappedDek,
        string $wrappedDekNonce,
        int $version,
        string $fingerprint,
    ): self {
        $key = new self();
        $key->ciphertext = $ciphertext;
        $key->nonce = $nonce;
        $key->wrappedDek = $wrappedDek;
        $key->wrappedDekNonce = $wrappedDekNonce;
        $key->version = $version;
        $key->fingerprint = $fingerprint;

        return $key;
    }

    public function isConfigured(): bool
    {
        return $this->isEncrypted() || $this->hasLegacyPlaintext();
    }

    public function isEncrypted(): bool
    {
        return $this->ciphertext !== null && $this->ciphertext !== '';
    }

    public function hasLegacyPlaintext(): bool
    {
        return $this->legacyPlaintext !== null
            && trim($this->legacyPlaintext) !== '';
    }

    /**
     * Transitional read for the bounded migration service only.
     *
     * Runtime callers must use the cipher service, never this method.
     */
    public function legacyValueForMigration(): ?string
    {
        return $this->legacyPlaintext;
    }

    public function getCiphertext(): ?string
    {
        return $this->ciphertext;
    }

    public function getNonce(): ?string
    {
        return $this->nonce;
    }

    public function getWrappedDek(): ?string
    {
        return $this->wrappedDek;
    }

    public function getWrappedDekNonce(): ?string
    {
        return $this->wrappedDekNonce;
    }

    public function getVersion(): ?int
    {
        return $this->version;
    }

    public function getFingerprint(): ?string
    {
        return $this->fingerprint;
    }

    /**
     * JSON output is deliberately reduced to configuration state.
     *
     * @return array{configured:bool}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['configured' => $this->isConfigured()];
    }

    /** @return array{configured:bool} */
    public function __debugInfo(): array
    {
        return ['configured' => $this->isConfigured()];
    }
}
