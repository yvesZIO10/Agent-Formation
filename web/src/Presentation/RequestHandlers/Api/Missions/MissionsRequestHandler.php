<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Missions;

use AgentWork\Application\ConnectionGrants;
use AgentWork\Application\MissionAccess;
use AgentWork\Application\MissionService;
use AgentWork\Application\AgentDefinitions;
use AgentWork\Application\OperationGateway;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\MissionStore;
use AgentWork\Infrastructure\RuntimeProfile;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route('/missions', RequestMethod::GET)]
#[Route('/missions', RequestMethod::POST)]
#[Route('/missions/preparations/[uuid:preparationId]', RequestMethod::GET)]
#[Route('/missions/preparations/[uuid:preparationId]/launch', RequestMethod::POST)]
#[Route('/missions/preparations/[uuid:preparationId]/cancel', RequestMethod::POST)]
#[Route('/missions/catalogue', RequestMethod::GET)]
#[Route('/missions/connections', RequestMethod::GET)]
#[Route('/missions/connectors', RequestMethod::GET)]
#[Route('/missions/folders', RequestMethod::GET)]
#[Route('/missions/routine-templates', RequestMethod::GET)]
#[Route('/missions/sources', RequestMethod::GET)]
#[Route('/missions/mandates', RequestMethod::GET)]
#[Route('/missions/mandates', RequestMethod::POST)]
#[Route('/missions/delegations', RequestMethod::GET)]
#[Route('/missions/triggers', RequestMethod::GET)]
#[Route('/missions/triggers/[uuid:triggerId]/[pause|resume|delete|run|renew:triggerAction]', RequestMethod::POST)]
#[Route('/missions/triggers/[uuid:triggerId]/runs', RequestMethod::GET)]
#[Route('/missions/routines', RequestMethod::POST)]
#[Route('/missions/routines/[uuid:routineId]', RequestMethod::POST)]
#[Route('/missions/schedules/[uuid:scheduleId]', RequestMethod::GET)]
#[Route('/missions/schedules/[uuid:scheduleId]/[accept|decline:scheduleAction]', RequestMethod::POST)]
#[Route('/missions/mandates/[uuid:mandateId]/revoke', RequestMethod::POST)]
#[Route('/missions/mandates/[uuid:mandateId]/renew', RequestMethod::POST)]
#[Route('/missions/configurations', RequestMethod::GET)]
#[Route('/missions/delegations', RequestMethod::POST)]
#[Route('/missions/triggers/[uuid:triggerId]/disable', RequestMethod::POST)]
#[Route('/missions/delegations/[uuid:grantId]/revoke', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/history', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/commands', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]/[message|cancel|delete|share|budget|resume|continue-claude:action]', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/operations/[uuid:operationId]/[decision|answer|estimate:operationAction]', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/artifacts/[uuid:artifactId]/share', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/artifacts/[uuid:artifactId]/canvas', RequestMethod::POST)]
#[Route('/missions/[uuid:missionId]/artifacts/[uuid:artifactId]/opened', RequestMethod::POST)]
final class MissionsRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private MissionStore $store, private MissionService $service, private MissionAccess $access,
        private RuntimeProfile $profile, private OperationGateway $operations, private ConnectionGrants $grants, private \AgentWork\Application\MissionTriggers $triggers,
        private \AgentWork\Application\MissionConfigurations $configurations, private \AgentWork\Application\MissionSourceCatalogue $sources,
        private \AgentWork\Application\MissionDeliverableSharing $deliverables,
        private ?AgentDefinitions $agentDefinitions = null, private ?\AgentWork\Application\AgentSchedules $schedules = null,
        private ?\AgentWork\Application\AgentConnectors $connectors = null, private ?\AgentWork\Application\RoutineTemplates $templates = null,
        private ?\AgentWork\Application\MissionMedia $media = null, private ?\AgentWork\Application\McpForAgents $mcp = null) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $workspace = $request->getAttribute(WorkspaceEntity::class);
            $user = $request->getAttribute(UserEntity::class);
            if (!$workspace instanceof WorkspaceEntity || !$user instanceof UserEntity) { throw new MissionException('authentication_required', 401); }
            $this->access->member($workspace, $user);
            $ws = (string) $workspace->getId();
            $path = $request->getUri()->getPath();
            $post = $request->getMethod() === 'POST';
            $key = trim($request->getHeaderLine('Idempotency-Key'));
            if ($post && (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key))) { throw new MissionException('idempotency_key_required', 422); }
            $input = $this->payload($request);
            $missionId = $request->getAttribute('missionId');
            $preparations = new \AgentWork\Application\MissionPreparations($this->store, $this->access, $this->agentDefinitions);
            // Un automatisme proposé par le chat : seule la personne l'active.
            if ($scheduleId = $request->getAttribute('scheduleId')) {
                if (!$this->schedules) { throw new MissionException('missions_disabled', 422); }
                return $this->json(match ($request->getAttribute('scheduleAction')) {
                    'accept' => $this->schedules->accept($scheduleId, $workspace, $user, (string) ($input['timezone'] ?? 'UTC'), $input['credit_cap'] ?? null),
                    'decline' => $this->schedules->decline($scheduleId, $workspace, $user),
                    default => $this->schedules->read($scheduleId, $workspace, $user),
                });
            }
            // Une routine créée ou modifiée depuis la page Routines : le formulaire vaut accord.
            if (str_contains($path, '/missions/routines')) {
                if (!$this->schedules) { throw new MissionException('missions_disabled', 422); }
                $timezone = (string) ($input['timezone'] ?? 'UTC');
                $routineId = $request->getAttribute('routineId');
                return $this->json($routineId
                    ? $this->schedules->updateRoutine($routineId, $workspace, $user, $input, $timezone, $key)
                    : $this->schedules->createRoutine($workspace, $user, $input, $timezone, $key));
            }
            if ($preparationId = $request->getAttribute('preparationId')) {
                if (str_ends_with($path, '/launch')) { return $this->json(MissionService::publicView($preparations->launch($preparationId, $workspace, $user, $input, $key, $this->service), (string) $user->getId())); }
                if (str_ends_with($path, '/cancel')) { return $this->json($preparations->cancel($preparationId, $workspace, $user)); }
                return $this->json($preparations->read($preparationId, $workspace, $user));
            }
            if (str_ends_with($path, '/sources')) { return $this->json($this->sources->list($workspace, $user, (string) ($request->getQueryParams()['type'] ?? 'library_item'), (int) ($request->getQueryParams()['offset'] ?? 0))); }
            if ($mandateId = $request->getAttribute('mandateId')) {
                if (str_ends_with($path, '/renew')) { return $this->json((new \AgentWork\Application\MissionMandates($this->store))->renew($mandateId, $ws, (string) $user->getId(), $input, $key)); }
                $mandate = $this->store->get($mandateId, $ws);
                if ($mandate['kind'] !== 'mandate' || $mandate['owner_id'] !== (string) $user->getId()) { throw new MissionException('mandate_not_found', 404); }
                $mandate['status'] = 'revoked'; return $this->json($this->store->save($mandate));
            }
            if (str_ends_with($path, '/mandates')) { return $this->json($post ? (new \AgentWork\Application\MissionMandates($this->store))->create($ws, (string) $user->getId(), $input, $key) : ['data' => array_values(array_filter(iterator_to_array($this->store->all('mandate', $ws), false), fn ($r) => $r['owner_id'] === (string) $user->getId()))]); }
            // Les connecteurs qu'une routine peut proposer, et ceux que la personne a déjà connectés.
            // Les modèles de routine préparés par l'admin, que cet espace peut utiliser.
            if (str_ends_with($path, '/routine-templates')) {
                return $this->json(['data' => $this->templates?->availableFor($workspace, $user) ?? []]);
            }
            // Les dossiers qu'une routine peut recevoir, avec la règle de l'enregistrement.
            if (str_ends_with($path, '/missions/folders')) { return $this->json(['data' => $this->access->usableFolders($workspace, $user)]); }
            if (str_ends_with($path, '/connectors')) { return $this->json(['data' => $this->connectors?->offered($workspace, $user) ?? []]); }
            if (str_ends_with($path, '/connections')) { return $this->json(['data' => $this->grants->visible($workspace, $user)]); }
            if (str_ends_with($path, '/configurations')) { return $this->json(['data' => $this->configurations->visible($workspace, $user)]); }
            if (str_ends_with($path, '/triggers')) { return $this->json(['data' => array_values(array_filter(iterator_to_array($this->store->all('trigger', $ws), false), fn ($r) => $r['owner_id'] === (string) $user->getId() && $r['status'] !== 'deleted'))]); }
            if ($triggerId = $request->getAttribute('triggerId')) {
                $trigger = $this->store->get($triggerId, $ws);
                if ($trigger['kind'] !== 'trigger' || $trigger['owner_id'] !== (string) $user->getId() || $trigger['status'] === 'deleted') { throw new MissionException('trigger_not_found', 404); }
                // Supprimer retire aussi l'accord donné : rien ne pourra plus partir en son nom.
                if ($request->getAttribute('triggerAction') === 'delete') {
                    $mandate = $this->store->get((string) $trigger['payload']['mandate_id'], $ws);
                    if ($mandate['status'] === 'active') { $mandate['status'] = 'revoked'; $this->store->save($mandate); }
                    $trigger['status'] = 'deleted'; $this->store->save($trigger);
                    return $this->json(['status' => 'deleted']);
                }
                if (str_ends_with($path, '/runs')) { return $this->json(['data' => $this->triggers->runs($trigger)]); }
                if ($request->getAttribute('triggerAction') === 'renew') {
                    if (!$this->schedules) { throw new MissionException('missions_disabled', 422); }
                    return $this->json($this->schedules->renewRoutine($triggerId, $workspace, $user, $key));
                }
                if ($request->getAttribute('triggerAction') === 'run') {
                    return $this->json(MissionService::publicView($this->triggers->runNow($trigger, $workspace, $user, $key), (string) $user->getId()));
                }
                // Une routine « une seule fois » déjà exécutée ne se reprend pas : on la modifie.
                if ($trigger['status'] === 'completed') { throw new MissionException('routine_completed', 409); }
                // Reprendre une routine en pause compte dans les routines actives du forfait.
                if ($request->getAttribute('triggerAction') === 'resume' && $trigger['status'] !== 'active' && $this->schedules) { $this->schedules->assertActiveLimit($workspace); }
                $previousStatus = $trigger['status'];
                $trigger['status'] = $request->getAttribute('triggerAction') === 'resume' ? 'active' : 'disabled';
                // Reprendre après une pause garde le rythme (le lundi reste le lundi) ;
                // seul un calendrier interrompu (« À reprendre ») repart une fois tout de suite.
                if ($trigger['status'] === 'active' && $trigger['payload']['type'] === 'schedule') {
                    $caughtUp = $previousStatus === 'catchup_pending';
                    $next = $caughtUp ? time() : (int) $trigger['next_at'];
                    while (!$caughtUp && $next <= time()) {
                        // With its monthly or quarterly rhythm: without it, « Resume » set it to the next day (27/10).
                        $next = \AgentWork\Application\MissionSchedule::following($trigger['payload'], $next);
                    }
                    $trigger['next_at'] = $next;
                } elseif ($trigger['status'] === 'active') { $trigger['next_at'] = PHP_INT_MAX; }
                if ($trigger['status'] === 'active') {
                    foreach ($this->store->all('event_delivery', $ws, $trigger['id']) as $delivery) {
                        if ($delivery['status'] !== 'blocked') { continue; }
                        $delivery['status'] = 'pending'; $delivery['next_at'] = 0; $this->store->save($delivery);
                    }
                }
                $this->store->save($trigger); return $this->json(['status' => $trigger['status']]);
            }
            if (str_ends_with($path, '/catalogue')) {
                $models = [];
                if ($this->profile->enabled($ws)) { foreach ($this->profile->catalogue() as $name) { $p = $this->profile->model($name); $models[] = ['provider' => \AgentWork\Domain\Provider::profile($p), 'id' => $name, 'label' => $p['label'] ?? $name, 'tools' => array_keys($p['tools'] ?? []), 'tool_labels' => array_map(fn ($t) => $t['label'] ?? $t['description'] ?? '', $p['tools'] ?? []), 'connection_tools' => array_keys(array_filter($p['tools'] ?? [], fn ($t) => ($t['handler'] ?? '') === 'composio'))]; } }
                return $this->json([
                    'models' => $models,
                    // The client may launch one of these with POST /missions
                    // and { agent_id, prompt }. The server resolves the
                    // immutable execution snapshot again at that moment.
                    // Même règle que l'outil du chat : un espace non admis ne voit aucun Agent.
                    'agents' => $this->profile->enabled($ws) ? array_map(
                        // « Utilise : … » là où l'on choisit un Agent (28/09, t22) : ses connexions MCP pour cette personne.
                        fn ($agent) => $agent + ['mcp_connections' => ($agent['mcp']['accepts'] ?? false) === true && $this->mcp
                            ? $this->mcp->namesForAgent($ws, (string) $user->getId(), $agent['id']) : []],
                        $this->agentDefinitions?->availableFor($workspace, $user) ?? []) : [],
                    'can_publish_platform' => $user->getRole() === \User\Domain\ValueObjects\Role::ADMIN,
                    'can_review_privacy' => $workspace->getOwner()->getId()->equals($user->getId()),
                ]);
            }
            if ($grantId = $request->getAttribute('grantId')) {
                $grant = $this->store->get($grantId, $ws);
                if (!in_array($grant['kind'], ['delegation', 'microsoft_delegation'], true) || $grant['owner_id'] !== (string) $user->getId()) { throw new MissionException('delegation_not_found', 404); }
                $grant['status'] = 'revoked'; $this->store->save($grant);
                return $this->json(['status' => 'revoked']);
            }
            if (str_ends_with($path, '/delegations')) { return $this->json($post ? $this->grants->grant($workspace, $user, $input, $key) : ['data' => array_values(array_filter([...iterator_to_array($this->store->all('delegation', $ws), false), ...iterator_to_array($this->store->all('microsoft_delegation', $ws), false)], fn ($r) => $r['owner_id'] === (string) $user->getId()))]); }
            if (!$missionId) {
                // Un travail part toujours d'un Agent de /admin/agents : plus de composition libre.
                if ($post && !is_string($input['agent_id'] ?? null) && !str_starts_with((string) ($input['configuration_id'] ?? ''), 'agent:')) { throw new MissionException('agent_required', 422); }
                if ($post) { return $this->json(MissionService::publicView($this->service->create($workspace, $user, $input, $key), (string) $user->getId())); }
                $offset = max(0, (int) ($request->getQueryParams()['offset'] ?? 0));
                $conversation = trim((string) ($request->getQueryParams()['conversation'] ?? '')) ?: null;
                $rows = $this->service->visible($workspace, $user, $offset, mb_substr((string) ($request->getQueryParams()['q'] ?? ''), 0, 200), 51,
                    (string) ($request->getQueryParams()['without_chat'] ?? '') === '1', $conversation);
                // Le panneau « Livrables » d'une conversation lit ses documents
                // sans ouvrir chaque demande une à une.
                if ($conversation !== null) {
                    foreach ($rows as &$row) { $row['artifacts'] = array_map(fn ($artifact) => $this->deliverables->view($artifact, $user), $this->store->list('artifact', $ws, $row['id'])); }
                    unset($row);
                }
                return $this->json(['data' => array_slice($rows, 0, 50), 'next_offset' => count($rows) > 50 ? $offset + 50 : null]);
            }
            $mission = $this->store->get($missionId, $ws);
            $stopping = in_array($request->getAttribute('action'), ['cancel', 'delete', 'resume'], true);
            $this->access->assert($mission, $workspace, $user, $stopping, !$stopping);
            if (str_ends_with($path, '/commands')) {
                $commandKey = $request->getQueryParams()['key'] ?? null;
                if (!is_string($commandKey) || !preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $commandKey)) { throw new MissionException('invalid_command_key', 422); }
                $command = $this->store->byKey('command', $ws, $missionId . ':' . $commandKey);
                $found = $command !== null && $command['owner_id'] === (string) $user->getId();
                return $this->json(['found' => $found, 'status' => $found ? $command['status'] : null]);
            }
            if ($request->getAttribute('action') === 'continue-claude') { return $this->json(MissionService::publicView($this->service->continueWithClaude($mission, $workspace, $user, $input, $key), (string) $user->getId())); }
            if (str_ends_with($path, '/history')) {
                $before = $request->getQueryParams()['before'] ?? null;
                if ($before !== null && !is_string($before)) { throw new MissionException('invalid_history_cursor', 422); }
                $reset = false;
                try { $rows = $this->store->history($ws, $missionId, $before); }
                catch (MissionException $error) {
                    if ($error->reason !== 'mission_resource_not_found') { throw $error; }
                    $reset = true; $rows = $this->store->history($ws, $missionId);
                }
                $more = count($rows) > 50; $rows = array_slice($rows, 0, 50); $entries = [];
                foreach ($rows as $row) {
                    $p = $row['payload']; $text = ''; $role = 'activity';
                    if ($row['kind'] === 'command' && ($p['type'] ?? '') === 'message') { $text = $p['text'] ?? ''; $role = 'instruction'; }
                    $type = null; $detail = '';
                    if ($row['kind'] === 'item') { [$role, $type, $text, $detail] = MissionService::itemView($p['item'] ?? []); }
                    if ($row['kind'] === 'operation') { $text = $p['name'] ?? ''; }
                    if ($row['kind'] === 'attempt') { $text = __('Attempt :number', [':number' => (string) ($p['number'] ?? '')]); }
                    if ($row['kind'] === 'subagent') { $text = $p['name'] ?? __('Delegated assistant'); }
                    $entries[] = ['id' => $row['id'], 'kind' => $row['kind'], 'role' => $role, 'type' => $type, 'text' => $text, 'detail' => $detail, 'status' => $row['status'],
                        'subagent_id' => $p['item']['subagent_id'] ?? ($row['kind'] === 'subagent' ? ($p['id'] ?? null) : null),
                        'details_available' => $row['kind'] !== 'subagent' || !empty($p['result_available']), 'created_at' => $row['created_at'],
                        // L'outil et ses arguments utiles : le fil dit « Créer le fichier test.docx » au lieu de montrer la commande (25/09).
                        'tool' => $row['kind'] === 'item' ? self::toolSummary($p['item'] ?? []) : null,
                        // Une précision écrite par la personne pendant le travail (commande « message »), pas un
                        // message de la plateforme : le fil la montre à sa place (25/09).
                        'from_person' => $row['kind'] === 'command' && ($p['type'] ?? '') === 'message' && isset($p['actor_id'])];
                }
                return $this->json(['data' => $entries, 'next_cursor' => $more ? end($rows)['id'] : null, 'cursor_reset' => $reset]);
            }
            if ($artifactId = $request->getAttribute('artifactId')) {
                return $this->json(match (true) {
                    str_ends_with($path, '/canvas') => $this->deliverables->canvas($mission, $workspace, $user, $artifactId),
                    str_ends_with($path, '/opened') => $this->deliverables->opened($mission, $workspace, $user, $artifactId),
                    default => $this->deliverables->share($mission, $workspace, $user, $artifactId, $input, $key),
                });
            }
            if ($operationId = $request->getAttribute('operationId')) {
                $this->access->assert($mission, $workspace, $user, true);
                $operation = $this->store->get($operationId, $ws);
                if ($operation['parent_id'] !== $missionId) { throw new MissionException('operation_not_found', 404); }
                if ($request->getAttribute('operationAction') === 'answer') {
                    $this->operations->answer($operation, (string) $user->getId(), (string) ($input['fingerprint'] ?? ''),
                        is_array($input['selected'] ?? null) ? $input['selected'] : [], (string) ($input['text'] ?? ''),
                        is_array($input['more'] ?? null) ? $input['more'] : []);
                    return $this->json(['status' => 'answered']);
                }
                // Le coût de la version modifiée, avant de l'autoriser (27/09).
                if ($request->getAttribute('operationAction') === 'estimate') {
                    $tools = $mission['payload']['configuration']['profile']['tools'] ?? [];
                    $edited = \AgentWork\Application\OperationGateway::editedArguments($operation['payload']['arguments'] ?? [], is_array($input['arguments'] ?? null) ? $input['arguments'] : []);
                    return $this->json(['estimated_credits' => $this->estimated($mission, $tools[$operation['payload']['name']]['handler'] ?? '', $edited)]);
                }
                $this->operations->approve($operation, (string) $user->getId(), (string) ($input['fingerprint'] ?? ''),
                    ($input['approve'] ?? false) === true, (string) ($input['reason'] ?? ''), ($input['always'] ?? false) === true,
                    is_array($input['arguments'] ?? null) ? $input['arguments'] : null);
                return $this->json(['status' => 'accepted']);
            }
            if ($post) { return $this->json(MissionService::publicView($this->service->command($mission, $workspace, $user, $request->getAttribute('action'), $input, $key), (string) $user->getId())); }
            // Le nom métier de l'action vient de la version que cette mission
            // exécute, pas du catalogue courant : c'est celui que la personne a
            // accepté, et il rend l'autorisation lisible sans identifiant technique.
            $tools = $mission['payload']['configuration']['profile']['tools'] ?? [];
            $operations = array_map(fn ($o) => ['id' => $o['id'], 'status' => $o['status'], 'name' => $o['payload']['name'],
                'label' => $o['payload']['label'] ?? $tools[$o['payload']['name']]['label'] ?? null, 'native_provider' => $o['payload']['native_provider'] ?? null,
                'arguments' => $this->presentable($o['payload']['edited_arguments'] ?? $o['payload']['arguments'] ?? []),
                'raw_arguments' => $o['status'] === 'waiting_approval' ? ($o['payload']['arguments'] ?? []) : null, 'edited' => isset($o['payload']['edited_arguments']), 'context' => $o['payload']['context'] ?? [], 'fingerprint' => $o['payload']['fingerprint'], 'result' => $o['payload']['result'],
                // Ce que l'accord va coûter : « Autoriser » sur un plan vidéo ne disait pas ses ~460 crédits (recette 26/09).
                'estimated_credits' => $o['status'] === 'waiting_approval' ? $this->estimated($mission, $tools[$o['payload']['name']]['handler'] ?? '', $o['payload']['arguments'] ?? []) : null], $this->store->list('operation', $ws, $missionId));
            return $this->json(MissionService::publicView($mission, (string) $user->getId()) + ['waiting_for' => $this->waitingFor($mission, $user),
                'events' => $this->store->events($missionId, (int) ($request->getQueryParams()['after'] ?? 0)),
                'items' => array_column($this->store->list('item', $ws, $missionId), 'payload'), 'operations' => $operations,
                // Une coupure se signale le temps du rattrapage, pas pour toujours : chaque reprise du flux en note une (30/09).
                'stream_gap' => count(array_filter($this->store->list('stream', $ws, $missionId), fn ($s) => ($s['payload']['gap_at'] ?? 0) > time() - 30)) > 0,
                'subagents' => array_column($this->store->list('subagent', $ws, $missionId), 'payload'),
                'attempts' => array_map(fn ($a) => ['id' => $a['id'], 'number' => $a['payload']['number'], 'status' => $a['status'], 'created_at' => $a['created_at']], $this->store->list('attempt', $ws, $missionId)),
                'artifacts' => array_map(fn ($artifact) => $this->deliverables->view($artifact, $user), $this->store->list('artifact', $ws, $missionId)),
                // Tout ce que l'Agent a créé en chemin, montré dans le chat (26/09).
                'creations' => $this->media?->creations($mission) ?? []]);
        } catch (MissionException $error) { return new JsonResponse(['code' => $error->reason, 'message' => $error->reason], StatusCode::from($error->httpStatus)); }
    }
    /**
     * Le travail qui occupe la place quand celui-ci attend son tour : « attend son tour »
     * ne disait pas qui, et un travail en pause depuis 6 h bloquait sans qu'on le sache (25/09).
     * Celui d'une autre personne ou d'un autre espace ne se nomme pas : sa demande lui appartient.
     */
    /** Ce que coûtera une génération en attente d'accord, pour l'afficher sur la carte. */
    private function estimated(array $mission, string $handler, array $arguments): ?float
    {
        if (!$this->media || !in_array($handler, ['generate_image', 'generate_video', 'generate_voice', 'generate_music'], true)) { return null; }
        try { $credits = $this->media->estimate($mission, $handler, $arguments); } catch (\Throwable) { return null; }
        return $credits > 0 ? round($credits, 2) : null;
    }
    /**
     * Ce qu'une action montre à la personne : un modèle par son nom commercial, jamais
     * par son identifiant chez le fournisseur (« fal-ai/… » s'affichait, recette 26/09).
     */
    private function presentable(array $arguments): array
    {
        if (is_string($arguments['model'] ?? null)) {
            $arguments['model'] = $this->media?->modelName($arguments['model']) ?? preg_replace('#^[a-z0-9-]+-ai/#', '', $arguments['model']);
        }
        // La mise en scène par ses noms du Studio (« Lumière : Heure dorée »), pas « light golden » (recette 27/09).
        if (is_array($arguments['cinema'] ?? null)) {
            $named = [];
            foreach (\Ai\Infrastructure\Services\StudioPrompt::groups() as $group) {
                if (!isset($arguments['cinema'][$group['key']])) { continue; }
                $value = (string) $arguments['cinema'][$group['key']];
                $option = array_values(array_filter($group['options'], fn ($o) => (string) $o['value'] === $value))[0] ?? null;
                $named[$group['label']] = $option['label'] ?? $value;
            }
            $arguments['cinema'] = $named + array_diff_key($arguments['cinema'], array_flip(array_column(\Ai\Infrastructure\Services\StudioPrompt::groups(), 'key')));
        }
        return $arguments;
    }
    /** Le nom d'un outil natif et ce qui se dit de ses arguments ; le contenu d'un fichier écrit ne voyage pas. */
    private static function toolSummary(array $item): ?array
    {
        $type = $item['type'] ?? '';
        if ($type === 'command_execution') { return ['name' => 'bash', 'arguments' => ['command' => mb_substr((string) (is_array($item['command'] ?? null) ? implode(' ', $item['command']) : ($item['command'] ?? '')), 0, 2000)]]; }
        // Avant le 25/09 un outil natif n'était marqué que par l'étiquette « Claude » (ClaudeMissionRunner::serverLabel).
        if ($type !== 'mcp_call') { return null; }
        // Une action Avatawork se dit par son libellé, comme un outil natif par sa phrase (recette 26/09).
        if (!empty($item['label'])) { return ['name' => (string) ($item['name'] ?? ''), 'arguments' => [], 'label' => (string) $item['label']]; }
        if (empty($item['native']) && ($item['server_label'] ?? '') !== 'Claude') { return null; }
        $args = $item['arguments'] ?? [];
        if (is_string($args)) { $args = json_decode($args, true) ?: []; }
        $kept = [];
        foreach (['command', 'file_path', 'path', 'url', 'query', 'pattern'] as $key) {
            if (is_scalar($args[$key] ?? null)) { $kept[$key] = mb_substr((string) $args[$key], 0, 2000); }
        }
        return ['name' => (string) ($item['name'] ?? ''), 'arguments' => $kept];
    }
    private function waitingFor(array $mission, UserEntity $user): ?array
    {
        if (($mission['payload']['execution_status'] ?? $mission['status']) !== 'queued' || !empty($mission['payload']['session_id'])) { return null; }
        // D'abord un travail du même espace : c'est en général lui qui tient la place (26/09).
        foreach ([...$this->store->slotHolders($mission['workspace_id']), ...$this->store->slotHolders()] as $holder) {
            if ($holder['id'] === $mission['id']) { continue; }
            $mine = $holder['owner_id'] === (string) $user->getId() && $holder['workspace_id'] === $mission['workspace_id'];
            return ['mine' => $mine, 'prompt' => $mine ? mb_substr((string) ($holder['payload']['prompt'] ?? ''), 0, 120) : null,
                'conversation_id' => $mine ? ($holder['payload']['conversation_id'] ?? null) : null];
        }
        return null;
    }
    private function json(array $data): JsonResponse { return new JsonResponse($data, headers: ['Cache-Control' => 'private, no-store']); }
}
