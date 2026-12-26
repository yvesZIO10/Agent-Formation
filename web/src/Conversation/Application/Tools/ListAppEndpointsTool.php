<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Assistant\Application\Words;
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
            'description' => "Donne les actions de l'application ouvertes au créateur, avec leur chemin et si une carte sera demandée : équipes, membres, invitations, apparence et couleurs, thème des guides, attestations, relances, suivi, bibliothèque, marketplace, coupons, crédits et facturation, postes, catégories, notifications, administration s'il est administrateur. "
                . 'Appelle-le avant call_app_api.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Un ou deux mots, en français ou tels qu\'ils sont dans les chemins (ex. "membres", "équipes", "apparence", "attestations", "relances", "webinars"). Vide : la carte des domaines.',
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

        $words = array_unique(Words::of((string) ($input['query'] ?? '')));
        $methodFilter = strtoupper(trim((string) ($input['method'] ?? '')));

        $all = $near = $domains = [];
        foreach ($mapper as $route) {
            $method = strtoupper($route->method->value);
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
            $about = AppApiPolicy::about($method, $friendlyPath);
            $said = ' ' . implode(' ', Words::of("{$friendlyPath} {$about}"));
            $found = count(array_filter($words, static fn(string $word): bool => str_contains($said, " {$word}")));
            if ($words !== [] && $found === 0) {
                continue;
            }

            // Estimate confirmation requirement on a representative sample path.
            $sample = preg_replace('/\[[^\]]+\]/', '00000000-0000-0000-0000-000000000000', $template) ?? $template;
            $sample = str_replace('{workspace}', '00000000-0000-0000-0000-000000000000', $sample);
            $requiresConfirm = AppApiPolicy::needsConfirmation($method, $sample);

            $action = ['method' => $method, 'path' => $friendlyPath, 'about' => $about, 'requires_confirmation' => $requiresConfirm];
            if ($found === count($words)) {
                $all[] = $action;
            } else {
                $near[] = $action;
            }
        }

        // Nothing holds all the words: what holds one of them.
        $all = $all === [] ? $near : $all;
        usort($all, static fn(array $a, array $b): int => [$a['path'], $a['method']] <=> [$b['path'], $b['method']]);
        ksort($domains);

        // Nothing asked, or nothing found: the overview.
        if ($all === [] || ($words === [] && $methodFilter === '')) {
            return [
                'workspace_id' => $workspaceId,
                'user_workspace_role' => $role,
                'is_platform_admin' => $isAdmin,
                'total_endpoints' => array_sum($domains),
                'domains' => $domains,
                'hint' => ($all === [] ? 'Aucune action ne porte ces mots : voici tous les domaines. ' : '')
                    . 'Passe un mot dans query (ex. "membres", "équipes", "apparence", "suivi") pour avoir les chemins précis.',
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
