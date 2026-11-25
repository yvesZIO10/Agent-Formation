<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Conversation\Application\AppApiPolicy;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use Easy\Router\Mapper\AttributeMapper;
use Presentation\AccessControls\WorkspaceAccessControl;
use Psr\Container\ContainerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

/**
 * Discovers the available API endpoints of the application dynamically from the router (PR 5).
 * Always reflects the live routes and filters out internal/blocked endpoints and admin routes for non-admins.
 */
class ListAppEndpointsTool implements ConversationTool
{
    public function __construct(
        private ContainerInterface $container,
        private WorkspaceAccessControl $ac,
    ) {
    }

    public function name(): string
    {
        return 'list_app_endpoints';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => 'Liste les endpoints de l\'API interne de l\'application accessibles au créateur (équipes, membres, invitations, apparence, thème des guides, certificats, relances, suivi, marketplace, coupons, facturation, postes, catégories, notifications, administration si admin). Utilise-le avant call_app_api pour connaître le chemin exact, la méthode HTTP et si une carte de confirmation sera demandée.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Filtre par mot-clé ou domaine (ex. "teams", "invitations", "appearance", "certificates", "reminders", "tracking", "listing", "coupons", "billing", "workstations", "categories", "sales", "admin"). Laisse vide pour obtenir la carte des domaines disponibles.',
                    ],
                    'method' => [
                        'type' => 'string',
                        'enum' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'],
                        'description' => 'Optionnel : filtrer par méthode HTTP.',
                    ],
                ],
            ],
        ];
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        /** @var AttributeMapper $mapper */
        $mapper = $this->container->get(AttributeMapper::class);
        $workspace = $conversation->getWorkspace();
        $workspaceId = (string) $workspace->getId();
        $isAdmin = $user->getRole() === Role::ADMIN;
        $role = $this->ac->roleOf($user, $workspace)?->value ?? 'unknown';

        $query = strtolower(trim((string) ($input['query'] ?? '')));
        $methodFilter = strtoupper(trim((string) ($input['method'] ?? '')));

        $all = [];
        $domains = [];
        foreach ($mapper as $route) {
            $rawMethod = $route->method;
            $method = strtoupper(is_object($rawMethod) && property_exists($rawMethod, 'value') ? (string) $rawMethod->value : (string) $rawMethod);
            $template = (string) $route->path;
            if (!in_array($method, AppApiPolicy::ALLOWED_METHODS, true)) {
                continue;
            }
            if (!AppApiPolicy::isDiscoverableTemplate($method, $template, $isAdmin)) {
                continue;
            }

            $friendlyPath = str_replace('/api/workspaces/[uuid:id]', '/api/workspaces/{workspace}', $template);
            $domain = self::domainOf($friendlyPath);
            $domains[$domain] = ($domains[$domain] ?? 0) + 1;

            if ($methodFilter !== '' && $method !== $methodFilter) {
                continue;
            }
            if ($query !== '' && !str_contains(strtolower($friendlyPath), $query) && !str_contains(strtolower($domain), $query)) {
                continue;
            }

            // Estimate confirmation requirement on a representative sample path.
            $sample = preg_replace('/\[[^\]]+\]/', '00000000-0000-0000-0000-000000000000', $template) ?? $template;
            $sample = str_replace('{workspace}', '00000000-0000-0000-0000-000000000000', $sample);
            $requiresConfirm = AppApiPolicy::needsConfirmation($method, $sample);

            $all[] = [
                'method' => $method,
                'path' => $friendlyPath,
                'domain' => $domain,
                'requires_confirmation' => $requiresConfirm,
            ];
        }

        usort($all, static fn(array $a, array $b): int => [$a['domain'], $a['path'], $a['method']] <=> [$b['domain'], $b['path'], $b['method']]);
        ksort($domains);

        // Without a filter, return the domain overview + first 60 key endpoints so context stays tight.
        if ($query === '' && $methodFilter === '' && count($all) > 60) {
            return [
                'workspace_id' => $workspaceId,
                'user_workspace_role' => $role,
                'is_platform_admin' => $isAdmin,
                'total_endpoints' => count($all),
                'domains' => $domains,
                'hint' => 'Passe un paramètre query (ex. "teams", "appearance", "invitations", "tracking", "billing", "listing") pour lister les routes précises d\'un domaine. Tu peux utiliser {workspace} dans les chemins de call_app_api.',
            ];
        }

        return [
            'workspace_id' => $workspaceId,
            'user_workspace_role' => $role,
            'is_platform_admin' => $isAdmin,
            'total_matches' => count($all),
            'endpoints' => array_slice($all, 0, 80),
            'truncated' => count($all) > 80,
            'hint' => 'Tu peux écrire {workspace} à la place de l\'identifiant d\'entreprise dans call_app_api.',
        ];
    }

    private static function domainOf(string $friendlyPath): string
    {
        if (str_starts_with($friendlyPath, '/admin/api/')) {
            $parts = explode('/', trim(substr($friendlyPath, strlen('/admin/api/')), '/'));

            return 'admin/' . ($parts[0] ?: 'root');
        }
        if (str_starts_with($friendlyPath, '/api/workspaces/{workspace}/')) {
            $rest = substr($friendlyPath, strlen('/api/workspaces/{workspace}/'));
            $parts = explode('/', trim($rest, '/'));

            return $parts[0] ?: 'workspace';
        }
        if (str_starts_with($friendlyPath, '/api/workspaces')) {
            return 'workspace';
        }
        $rest = substr($friendlyPath, strlen('/api/'));
        $parts = explode('/', trim($rest, '/'));

        return $parts[0] ?: 'api';
    }
}
