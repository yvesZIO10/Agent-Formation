<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Admin\Api;

use AgentWork\Application\AgentComposition;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

#[Route('/agents/settings', RequestMethod::GET)]
#[Route('/agents/settings', RequestMethod::PATCH)]
#[Route('/agents/profiles/[uuid:profileId]', RequestMethod::GET)]
#[Route('/agents/resources', RequestMethod::GET)]
#[Route('/agents/resources', RequestMethod::POST)]
#[Route('/agents/resources/[uuid:resourceId]', RequestMethod::GET)]
#[Route('/agents/resources/[uuid:resourceId]', RequestMethod::PATCH)]
#[Route('/agents/resources/[uuid:resourceId]', RequestMethod::DELETE)]
#[Route('/agents/skills/upload', RequestMethod::POST)]
#[Route('/agents/skills/anthropic', RequestMethod::POST)]
#[Route('/agents/resource-definition', RequestMethod::GET)]
#[Route('/agents/model-definition', RequestMethod::GET)]
final class AgentBuilderAdministrationRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private AgentComposition $composition,
        private \AgentWork\Infrastructure\Persistence\MissionStore $store, private \AgentWork\Application\AgentManagedResources $resources,
        private \AgentWork\Infrastructure\RuntimeProfile $runtime,
        private \Workspace\Domain\Repositories\WorkspaceRepositoryInterface $workspaces, private \AgentWork\Application\AgentSkills $skills) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $user = $request->getAttribute(UserEntity::class);
            if (!$user instanceof UserEntity || $user->getRole() !== Role::ADMIN) { throw new MissionException('platform_administrator_required', 403); }
            if (str_ends_with($request->getUri()->getPath(), '/agents/model-definition')) {
                $model = $request->getQueryParams()['model'] ?? '';
                if (!is_string($model) || !in_array($model, $this->runtime->catalogue(), true)) { throw new MissionException('profile_not_found', 404); }
                return new JsonResponse(['profile' => $this->runtime->model($model)], headers: ['Cache-Control' => 'private, no-store']);
            }
            if (str_ends_with($request->getUri()->getPath(), '/agents/skills/anthropic')) {
                return new JsonResponse(['data' => $this->skills->importAnthropicSkills($user)]);
            }
            if (str_ends_with($request->getUri()->getPath(), '/agents/skills/upload')) {
                $key = $request->getHeaderLine('Idempotency-Key');
                if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }
                $input = json_decode(json_encode($request->getParsedBody()), true) ?? [];
                $zip = base64_decode((string) ($input['data'] ?? ''), true);
                if ($zip === false) { throw new MissionException('invalid_skill_archive', 422); }
                $id = is_string($input['resource_id'] ?? null) && $input['resource_id'] !== '' ? $input['resource_id'] : null;
                return new JsonResponse($this->skills->upload($user, $zip, $key, $id, isset($input['revision']) ? (int) $input['revision'] : null));
            }
            if (str_ends_with($request->getUri()->getPath(), '/agents/resource-definition')) {
                $reference = $request->getQueryParams()['reference'] ?? '';
                $resource = is_string($reference) ? ($this->composition->resources()[$reference] ?? null) : null;
                if (!$resource) { throw new MissionException('resource_not_found', 404); }
                return new JsonResponse(['payload' => ['kind' => $resource['kind'], 'provider' => $resource['provider'],
                    'name' => $resource['label'], 'description' => $resource['description'], 'workspace_ids' => [], 'definition' => $resource['value']]],
                    headers: ['Cache-Control' => 'private, no-store']);
            }
            if ($id = $request->getAttribute('resourceId')) {
                if ($request->getMethod() === 'DELETE') {
                    $this->resources->delete($user, $id);
                    return new JsonResponse(['deleted' => true]);
                }
                if ($request->getMethod() === 'PATCH') {
                    $key = $request->getHeaderLine('Idempotency-Key');
                    if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }

                    $input = json_decode(json_encode($request->getParsedBody()), true) ?? [];
                    if (array_diff(array_keys($input), ['status', 'revision']) === []) {
                        return new JsonResponse($this->resources->setStatus($user, $id, filter_var($input['status'] ?? false, FILTER_VALIDATE_BOOL), (int) ($input['revision'] ?? 0)));
                    }
                    return new JsonResponse($this->resources->save($user, $input, $key, $id));
                }
                $row = $this->store->get($id, 'platform');
                if ($row['kind'] !== 'agent_resource') { throw new MissionException('resource_not_found', 404); }
                return new JsonResponse($row, headers: ['Cache-Control' => 'private, no-store']);
            }
            if (str_ends_with($request->getUri()->getPath(), '/agents/resources')) {
                if ($request->getMethod() === 'GET') {
                    return new JsonResponse(['data' => $this->resources->all($user)], headers: ['Cache-Control' => 'private, no-store']);
                }
                $key = $request->getHeaderLine('Idempotency-Key');
                if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }
                return new JsonResponse($this->resources->publish($user, json_decode(json_encode($request->getParsedBody()), true) ?? [], $key));
            }
            if ($id = $request->getAttribute('profileId')) {
                $row = $this->store->get($id, 'platform');
                if ($row['kind'] !== 'runtime_profile') { throw new MissionException('profile_not_found', 404); }
                return new JsonResponse(['profile' => $row['payload']['profile']], headers: ['Cache-Control' => 'private, no-store']);
            }
            if ($request->getMethod() === 'PATCH') {
                $input = json_decode(json_encode($request->getParsedBody()), true) ?? [];
                foreach (\AgentWork\Infrastructure\RuntimeProfile::ADJUSTABLE as $key) {
                    if (!array_key_exists($key, $input)) { continue; }
                    // Vide : pas de limite à ce niveau.
                    $value = $input[$key] ?? 0;
                    if (!is_int($value)) { throw new MissionException('invalid_runtime_setting', 422); }
                    $this->runtime->adjust($key, $value, (string) $user->getId());
                }
                foreach (\AgentWork\Infrastructure\RuntimeProfile::SETTINGS as $key) {
                    if (array_key_exists($key, $input)) { $this->runtime->configure($key, $input[$key], (string) $user->getId()); }
                }
            }
            $spaces = array_values(array_unique([...(array) $this->runtime->get('workspace_ids', []), ...(array) $this->runtime->get('stopped_workspace_ids', [])]));
            // Les modèles prêts et les ressources publiées, pour les écrans d'infrastructure.
            $runtimeModels = array_map(fn ($model) => ['id' => $model, 'runtime_model' => $model, 'status' => 'published',
                'payload' => ['model' => $model, 'label' => $this->runtime->model($model)['label'] ?? $model]], $this->runtime->catalogue());
            return new JsonResponse(['runtime_models' => $runtimeModels, 'resources' => $this->composition->catalogue(),
                'limits' => array_combine(['max_concurrent_missions', 'max_concurrent_workspace_missions'], $this->runtime->slots())
                    + ['max_mission_seconds' => (int) $this->runtime->get('max_mission_seconds', 0)],
                'activation' => ['enabled' => $this->runtime->get('enabled', false) === true, 'stage' => $this->runtime->get('stage'),
                    'workspace_ids' => array_values((array) $this->runtime->get('workspace_ids', [])),
                    'stopped_workspace_ids' => array_values((array) $this->runtime->get('stopped_workspace_ids', [])),
                    'workspace_labels' => $this->workspaceLabels($spaces)]], headers: ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $error) { return new JsonResponse(['code' => $error->reason, 'message' => $error->reason], StatusCode::from($error->httpStatus)); }
    }

    /** Les espaces par leur nom et leur propriétaire : des milliers gardent le nom par défaut. */
    private function workspaceLabels(array $ids): array
    {
        $labels = [];
        foreach ($ids as $id) {
            try {
                $workspace = $this->workspaces->ofId(new \Shared\Domain\ValueObjects\Id($id));
                $owner = $workspace->getOwner();
                $person = trim($owner->getFirstName()->value . ' ' . $owner->getLastName()->value);
                $labels[$id] = implode(' — ', array_filter([$workspace->getName()->value, implode(' · ', array_filter([$person, $owner->getEmail()?->value ?? '']))]));
            } catch (\Throwable) {
                // Un espace supprimé garde un libellé générique à l'écran.
            }
        }
        return $labels;
    }
}
