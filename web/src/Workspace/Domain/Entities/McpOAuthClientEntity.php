<?php

declare(strict_types=1);

namespace Workspace\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;

/**
 * Lot 15, PR 15.2: Public OAuth 2.1 client registered via RFC 7591 (`POST /oauth/mcp/register`)
 * for external MCP assistants (PKCE S256 required, no client secret).
 */
#[ORM\Entity]
#[ORM\Table(name: 'mcp_oauth_client')]
#[ORM\UniqueConstraint(name: 'uniq_mcp_oauth_client_id', columns: ['client_id'])]
class McpOAuthClientEntity
{
    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\Column(name: 'client_id', type: Types::STRING, length: 64, unique: true)]
    private string $clientId;

    #[ORM\Column(name: 'client_name', type: Types::STRING, length: 120)]
    private string $clientName;

    /** @var list<string> */
    #[ORM\Column(name: 'redirect_uris', type: Types::JSON)]
    private array $redirectUris;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /**
     * @param list<string> $redirectUris
     */
    public function __construct(string $clientId, string $clientName, array $redirectUris)
    {
        $cleanName = trim($clientName);
        if ($cleanName === '' || mb_strlen($cleanName) > 120) {
            throw new InvalidArgumentException('Le nom du client OAuth est requis (120 caractères max).');
        }
        if ($redirectUris === []) {
            throw new InvalidArgumentException('Au moins une URI de redirection valide est requise.');
        }

        $this->id = new Id();
        $this->clientId = $clientId;
        $this->clientName = $cleanName;
        $this->redirectUris = array_values($redirectUris);
        $this->createdAt = new DateTimeImmutable();
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getClientName(): string
    {
        return $this->clientName;
    }

    /** @return list<string> */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function allowsRedirectUri(string $uri): bool
    {
        return in_array($uri, $this->redirectUris, true);
    }

    public function getCreatedAt(): DateTimeInterface
    {
        return $this->createdAt;
    }
}
