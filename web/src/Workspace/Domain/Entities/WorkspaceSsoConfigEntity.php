<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;

/**
 * Lot 14, PR 14.3: Per-workspace SSO configuration (Microsoft Entra ID / Google Workspace).
 */
#[ORM\Entity]
#[ORM\Table(name: 'workspace_sso_config')]
#[ORM\Index(name: 'FK_WS_SSO_USER', columns: ['updated_by_id'])]
#[ORM\UniqueConstraint(name: 'UNIQ_WS_SSO_CONFIG', columns: ['workspace_id'])]
class WorkspaceSsoConfigEntity implements WorkspaceScoped
{
    public const PROVIDER_MICROSOFT = 'microsoft';
    public const PROVIDER_GOOGLE = 'google';
    public const PROVIDERS = [self::PROVIDER_MICROSOFT, self::PROVIDER_GOOGLE];

    public const DEFAULT_ROLES = ['learner', 'creator'];

    /**
     * Mail anyone can open: such a domain never proves a company.
     * ponytail: the big public providers only; add one when a client meets another.
     */
    private const PUBLIC_MAIL_DOMAINS = [
        'gmail.com', 'googlemail.com', 'msn.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com',
        'proton.me', 'protonmail.com', 'pm.me', 'mail.ru', 'mail.com', 'ymail.com', 'zoho.com',
        'orange.fr', 'wanadoo.fr', 'free.fr', 'sfr.fr', 'laposte.net',
    ];
    private const PUBLIC_MAIL_FAMILIES = '/\A(?:outlook|hotmail|live|yahoo|gmx|yandex)\.[a-z]{2,3}(?:\.[a-z]{2})?\z/';

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\OneToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, unique: true, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    #[ORM\Column(type: Types::STRING, length: 24, options: ['default' => self::PROVIDER_MICROSOFT])]
    private string $provider = self::PROVIDER_MICROSOFT;

    #[ORM\Column(type: Types::BOOLEAN, options: ['default' => false])]
    private bool $enabled = false;

    #[ORM\Column(name: 'tenant_id', type: Types::STRING, length: 128, nullable: true)]
    private ?string $tenantId = null;

    /** @var list<string> */
    #[ORM\Column(name: 'allowed_domains', type: Types::JSON)]
    private array $allowedDomains = [];

    #[ORM\Column(name: 'enforce_sso', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $enforceSso = false;

    #[ORM\Column(name: 'default_role', type: Types::STRING, length: 16, options: ['default' => 'learner'])]
    private string $defaultRole = 'learner';

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'updated_by_id', nullable: true, onDelete: 'SET NULL')]
    private ?UserEntity $updatedBy = null;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $updatedAt;

    public function __construct(WorkspaceEntity $workspace)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->updatedAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function getTenantId(): ?string
    {
        return $this->tenantId;
    }

    /** @return list<string> */
    public function getAllowedDomains(): array
    {
        return $this->allowedDomains;
    }

    /**
     * The allowed domains the workspace has proven it owns: the domain of a verified e-mail of its owner or of
     * an active admin, never a public mail domain. Read at each use, so a domain stops counting as soon as that
     * e-mail changes or that admin leaves.
     *
     * @return list<string>
     */
    public function provenDomains(): array
    {
        $owned = $this->workspace->verifiedManagerDomains();

        return array_values(array_filter(
            $this->allowedDomains,
            static fn(string $d): bool => in_array($d, $owned, true) && !self::isPublicMailDomain($d),
        ));
    }

    private static function isPublicMailDomain(string $domain): bool
    {
        return in_array($domain, self::PUBLIC_MAIL_DOMAINS, true) || preg_match(self::PUBLIC_MAIL_FAMILIES, $domain) === 1;
    }

    public function isEnforceSso(): bool
    {
        return $this->enforceSso;
    }

    public function getDefaultRole(): string
    {
        return $this->defaultRole;
    }

    public function getUpdatedBy(): ?UserEntity
    {
        return $this->updatedBy;
    }

    public function getUpdatedAt(): DateTimeInterface
    {
        return $this->updatedAt;
    }

    /** @param list<string> $domains */
    public function configure(
        string $provider,
        bool $enabled,
        ?string $tenantId,
        array $domains,
        bool $enforceSso,
        string $defaultRole,
        UserEntity $by,
    ): void {
        $prov = strtolower(trim($provider));
        if (!in_array($prov, self::PROVIDERS, true)) {
            throw new InvalidArgumentException('Fournisseur SSO invalide (microsoft ou google attendu).');
        }
        $role = strtolower(trim($defaultRole));
        if (!in_array($role, self::DEFAULT_ROLES, true)) {
            throw new InvalidArgumentException('Rôle par défaut invalide (learner ou creator attendu).');
        }
        $cleanTenant = trim((string) $tenantId);
        if ($cleanTenant !== '' && strlen($cleanTenant) > 128) {
            throw new InvalidArgumentException('Identifiant de locataire trop long (128 caractères max).');
        }

        $publicProviders = [
            'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'hotmail.fr', 'live.com', 'live.fr',
            'msn.com', 'yahoo.com', 'yahoo.fr', 'icloud.com', 'me.com', 'mac.com', 'proton.me', 'protonmail.com',
            'orange.fr', 'wanadoo.fr', 'free.fr', 'sfr.fr', 'laposte.net', 'gmx.com', 'gmx.fr', 'aol.com',
            'yandex.com', 'zoho.com', 'mail.com',
        ];
        $cleanDomains = [];
        $owned = $this->workspace->verifiedManagerDomains();
        foreach ($domains as $d) {
            $dom = strtolower(trim($d));
            if ($dom === '') {
                continue;
            }
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+\z/', $dom) !== 1) {
                throw new InvalidArgumentException("Domaine e-mail invalide : {$dom}.");
            }
            // Turned on, it holds proven domains only; turned off, it still saves, inert (public mail is always refused).
            if ($enabled && (!in_array($dom, $owned, true) || self::isPublicMailDomain($dom))) {
                throw new InvalidArgumentException(
                    "Le domaine {$dom} doit être celui de l’adresse e-mail vérifiée du propriétaire ou d’un administrateur de l’espace, et pas celui d’une messagerie publique.",
                );
            }
            if (self::isPublicMailDomain($dom) || in_array($dom, $publicProviders, true)) {
                throw new InvalidArgumentException("Les domaines grand public ({$dom}) ne peuvent pas être revendiqués pour le SSO d’entreprise.");
            }
            $cleanDomains[$dom] = $dom;
        }
        if (count($cleanDomains) > 20) {
            throw new InvalidArgumentException('20 domaines maximum autorisés.');
        }

        $this->provider = $prov;
        $this->enabled = $enabled;
        $this->tenantId = $cleanTenant === '' ? null : $cleanTenant;
        $this->allowedDomains = array_values($cleanDomains);
        $this->enforceSso = $enabled && $enforceSso;
        $this->defaultRole = $role;
        $this->updatedBy = $by;
        $this->updatedAt = new DateTimeImmutable();
    }
}
