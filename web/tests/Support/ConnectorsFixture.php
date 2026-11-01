<?php

declare(strict_types=1);

namespace Tests\Support;

use AgentWork\Application\McpForAgents;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Entities\SubscriptionEntity;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Domain\ValueObjects\PlanConfig;
use Billing\Domain\ValueObjects\Price;
use Billing\Domain\ValueObjects\Title;
use Mcp\Application\Services\ConnectorPolicy;
use Mcp\Domain\Entities\ConnectionEntity;
use Mcp\Domain\Entities\ConnectorEntity;
use Mcp\Domain\Repositories\ConnectorRepositoryInterface;
use Mcp\Domain\Services\ToolGrouper;
use Mcp\Domain\Services\ToolKeyFactory;
use Mcp\Domain\ValueObjects\AuthMode;
use Mcp\Domain\ValueObjects\HeaderSpecs;
use Mcp\Domain\ValueObjects\Name;
use Mcp\Domain\ValueObjects\Permission;
use Mcp\Domain\ValueObjects\ServerUrl;
use Mcp\Infrastructure\Credentials\Credential;
use Mcp\Infrastructure\Credentials\CredentialStore;
use Mcp\Infrastructure\OAuth\ClientRegistrar;
use Mcp\Infrastructure\OAuth\TokenClient;
use Mcp\Infrastructure\Secrets;
use Mcp\Infrastructure\Sync\HeaderParamReader;
use Mcp\Infrastructure\Sync\SchemaSanitiser;
use Mcp\Infrastructure\Sync\ToolSynchroniser;
use ReflectionClass;
use Shared\Infrastructure\Crypto\KeyProvider;
use Shared\Infrastructure\Crypto\OpenSslEncrypter;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * 5.1 connectors without a database or a network, for the Agents' tests:
 * real entities, real encryption, an in-memory repository. Bearer and
 * no-auth connections only -- OAuth refreshes are not exercised.
 */
final class ConnectorsFixture
{
    public readonly InMemoryConnectionRepository $connections;
    public readonly CredentialStore $credentials;
    public readonly McpForAgents $agents;
    public readonly Secrets $secrets;

    public function __construct(ConnectorRepositoryInterface $connectors)
    {
        $this->connections = new InMemoryConnectionRepository();
        $registrar = (new ReflectionClass(ClientRegistrar::class))->newInstanceWithoutConstructor();
        $this->secrets = new Secrets(new OpenSslEncrypter(new KeyProvider('base64:' . base64_encode(random_bytes(32)))));
        $this->credentials = new CredentialStore(
            $this->secrets,
            (new ReflectionClass(TokenClient::class))->newInstanceWithoutConstructor(),
            $registrar,
            $this->connections
        );
        $this->agents = new McpForAgents($this->connections, $this->credentials, $registrar, new ConnectorPolicy($connectors, true, true));
    }

    /** Gives the workspace a plan that allows its own connectors. */
    public static function allowConnectors(WorkspaceEntity $workspace): void
    {
        $plan = new PlanEntity(new Title('Connectors'), new Price(0), BillingCycle::MONTHLY);
        $plan->setConfig(new PlanConfig(['tools' => ['connectors' => true], 'connectors' => ['catalogue' => null, 'custom_cap' => null]]));
        $workspace->subscribe(new SubscriptionEntity($workspace, $plan->getSnapshot()));
    }

    /**
     * A ready connection with three tools: chercher_capacites (always), lire
     * (always, read-only), ecrire (ask).
     *
     * @param array<string,string> $headers
     */
    public function connection(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $name = "L'Agence X",
        array $headers = ['Authorization' => 'Bearer good-token-123456'],
        AuthMode $auth = AuthMode::NONE,
        string $url = 'https://mcp.example.com/api/mcp',
    ): ConnectionEntity {
        $connector = ConnectorEntity::forWorkspace($workspace, $user, new Name($name), new ServerUrl($url), $auth);
        $connector->setHeaderSpecs(new HeaderSpecs(array_map(fn ($h) => ['name' => $h, 'required' => true], array_keys($headers))));
        $connection = new ConnectionEntity($connector, $workspace, $user);
        $this->credentials->write($connection, new Credential($headers));

        $sync = new ReflectionClass(ToolSynchroniser::class);
        $instance = $sync->newInstanceWithoutConstructor();
        foreach (['sanitiser' => new SchemaSanitiser(), 'headers' => new HeaderParamReader(), 'keys' => new ToolKeyFactory(), 'grouper' => new ToolGrouper()] as $p => $v) {
            $sync->getProperty($p)->setValue($instance, $v);
        }
        $sync->getMethod('apply')->invoke($instance, $connection, [
            ['name' => 'chercher_capacites', 'description' => 'Cherche.', 'inputSchema' => ['type' => 'object']],
            ['name' => 'lire', 'description' => 'Lit.', 'inputSchema' => ['type' => 'object'], 'annotations' => ['readOnlyHint' => true]],
            ['name' => 'ecrire', 'description' => 'Écrit.', 'inputSchema' => ['type' => 'object']],
        ]);
        foreach ($connection->getTools() as $tool) {
            $tool->setPermission($tool->getRemoteName()->value === 'ecrire' ? Permission::ASK : Permission::ALWAYS);
        }
        $connection->markReady();
        $this->connections->add($connection);

        return $connection;
    }

    /**
     * Header values set once for the whole workspace by those who manage the
     * connector (k05): every member's connection sends them.
     *
     * @param array<string,string> $headers
     */
    public function share(ConnectorEntity $connector, array $headers): void
    {
        $connector->setSharedCredential($this->secrets->seal(
            (new Credential($headers))->toJson(),
            $connector->encryptionContext('shared_credential')
        ));
    }

    public function permission(ConnectionEntity $connection, string $tool, Permission $permission): void
    {
        foreach ($connection->getTools() as $t) {
            if ($t->getRemoteName()->value === $tool) {
                $t->setPermission($permission);
            }
        }
    }
}
