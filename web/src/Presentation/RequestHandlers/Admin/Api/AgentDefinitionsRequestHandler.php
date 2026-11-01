<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use AgentWork\Application\{AgentComposition, AgentDefinitions, MissionAdministration};
use AgentWork\Domain\{MissionException, Provider};
use AgentWork\Infrastructure\RuntimeProfile;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

#[Route('/agents', RequestMethod::GET)]
#[Route('/agents', RequestMethod::POST)]
#[Route('/agents/count', RequestMethod::GET)]
#[Route('/agents/catalogue', RequestMethod::GET)]
#[Route('/agents/import', RequestMethod::GET)]
#[Route('/agents/[uuid:id]', RequestMethod::GET)]
#[Route('/agents/[uuid:id]', RequestMethod::PATCH)]
#[Route('/agents/[uuid:id]', RequestMethod::DELETE)]
final class AgentDefinitionsRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private AgentDefinitions $agents,
        private MissionAdministration $missions,
        private AgentComposition $composition,
        private RuntimeProfile $runtime,
        private WorkspaceRepositoryInterface $workspaces,
        private ?\Composio\Application\ComposioToolkits $toolkits = null,
        private ?\Composio\Infrastructure\Http\ComposioToolkitDirectory $directory = null,
        private ?\Presentation\Services\AssistantAvatarService $avatars = null,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $user = $request->getAttribute(UserEntity::class);
            $path = $request->getUri()->getPath();
            $id = $request->getAttribute('id');

            if ($request->getMethod() === 'GET') {
                if (str_ends_with($path, '/count')) { return new JsonResponse(['count' => count($this->agents->all($user))]); }
                // Un agent de la console OpenAI ou Claude devient un nouvel Agent : on ne reprend
                // que son nom, ses consignes et son modèle ; le reste se choisit ici.
                if (str_ends_with($path, '/import')) {
                    $query = $request->getQueryParams();
                    $provider = ($query['provider'] ?? '') === Provider::ANTHROPIC ? Provider::ANTHROPIC : Provider::OPENAI;
                    return new JsonResponse($this->missions->import($user, (string) ($query['id'] ?? ''), $provider), headers: ['Cache-Control' => 'private, no-store']);
                }
                if (str_ends_with($path, '/catalogue')) { return new JsonResponse($this->catalogue($user, ($request->getQueryParams()['refresh'] ?? null) === '1'), headers: ['Cache-Control' => 'private, no-store']); }
                return new JsonResponse($id ? $this->withWorkspaceLabels($this->agents->read($user, $id)) : ['data' => $this->agents->all($user)], headers: ['Cache-Control' => 'private, no-store']);
            }

            $key = $request->getHeaderLine('Idempotency-Key');
            if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }
            $input = json_decode(json_encode($request->getParsedBody()), true) ?? [];
            if ($request->getMethod() === 'DELETE' && $id) {
                return new JsonResponse($this->agents->delete($user, $id, ($input['history'] ?? false) === true), headers: ['Cache-Control' => 'private, no-store']);
            }
            // Une nouvelle image arrive en base64 ; l'adresse déjà stockée repart telle quelle.
            // ponytail: rejouer une création avec image la stocke deux fois (409) ; clé par fichier si ça gêne.
            if (is_string($input['avatar'] ?? null) && !preg_match('#^https?://#i', $input['avatar']) && $this->avatars) {
                try { $input['avatar'] = $this->avatars->store($input['avatar']); }
                catch (\Throwable) { throw new MissionException('invalid_agent_avatar', 422); }
            }

            return new JsonResponse($this->agents->save($user, $input, $key, $id), StatusCode::OK, ['Cache-Control' => 'private, no-store']);
        } catch (MissionException $error) {
            // Administrators see why the engine refused a composition (OpenAI's message, or Claude's status).
            return new JsonResponse(['code' => $error->reason, 'message' => $error->reason]
                + ($error->reason === 'agent_composition_refused' && $error->detail !== null ? ['detail' => $error->detail] : []), StatusCode::from($error->httpStatus));
        }
    }

    private function catalogue(UserEntity $user, bool $refresh = false): array
    {
        $overview = $this->missions->overview($user, $refresh);
        $errors = $overview['provider_errors'] ?? [];
        $connections = $overview['provider_connections'] ?? [];

        return [
            'providers' => [
                Provider::OPENAI => [
                    'id' => Provider::OPENAI,
                    'name' => 'OpenAI',
                    'configured' => (bool) ($connections[Provider::OPENAI]['configured'] ?? false),
                    'available' => (bool) ($connections[Provider::OPENAI]['configured'] ?? false) && empty($errors[Provider::OPENAI]),
                    'reason' => $errors[Provider::OPENAI] ?? null,
                    'settings_url' => '/admin/settings/openai',
                ],
                Provider::ANTHROPIC => [
                    'id' => Provider::ANTHROPIC,
                    'name' => 'Claude',
                    'configured' => (bool) ($connections[Provider::ANTHROPIC]['configured'] ?? false),
                    'available' => (bool) ($connections[Provider::ANTHROPIC]['configured'] ?? false) && empty($errors[Provider::ANTHROPIC]),
                    'reason' => $errors[Provider::ANTHROPIC] ?? null,
                    'settings_url' => '/admin/settings/anthropic',
                ],
            ],
            // An agent may only use a model that has been prepared and
            // verified here.  The provider's raw catalogue remains visible in
            // Infrastructure when preparing a model, never in this editor.
            'models' => $this->availableModelChoices($overview['profiles'] ?? []),
            // A conseiller only answers the coordinator: any Claude model the key reaches (t20), a stronger one than the
            // qualified coordinators included. Its use is billed at Anthropic's list cost; the engine checks it when the Agent is saved.
            'advisor_models' => array_values(array_filter($overview['model_choices'] ?? [], fn ($choice) => ($choice['provider'] ?? '') === Provider::ANTHROPIC)),
            'resources' => $this->composition->catalogue(),
            // Les outils Composio ouverts dans Réglages : ceux qu'un Agent peut recevoir dans une routine.
            'connectors' => array_map(fn (string $slug) => ['id' => $slug, 'label' => $this->toolkits->label($slug), 'logo' => $this->toolkits->logo($slug) ?? $this->directory?->describe($slug)['logo']], $this->toolkits?->available() ?? []),
        ];
    }

    /**
     * L'écran montre les espaces choisis par leur nom et leur propriétaire :
     * des milliers d'espaces gardent le nom par défaut.
     */
    private function withWorkspaceLabels(array $agent): array
    {
        $labels = [];
        foreach ($agent['workspace_ids'] ?? [] as $workspaceId) {
            try {
                $workspace = $this->workspaces->ofId(new Id($workspaceId));
                $owner = $workspace->getOwner();
                $person = trim($owner->getFirstName()->value . ' ' . $owner->getLastName()->value);
                $labels[$workspaceId] = implode(' — ', array_filter([$workspace->getName()->value, implode(' · ', array_filter([$person, $owner->getEmail()?->value ?? '']))]));
            } catch (\Throwable) {
                // Un espace supprimé garde un libellé générique à l'écran.
            }
        }

        return $agent + ['workspace_labels' => $labels];
    }

    /** @param list<array<string,mixed>> $profiles */
    private function availableModelChoices(array $profiles): array
    {
        $choices = [];
        foreach ($profiles as $profile) {
            $payload = $profile['payload'] ?? [];
            $model = $payload['model'] ?? null;
            $provider = $payload['provider'] ?? null;
            if (($profile['status'] ?? null) !== 'published' || !is_string($model) || $model === '' || !is_string($provider)
                || (($payload['verification']['status'] ?? null) !== 'available')) { continue; }
            $choices[$provider . ':' . $model] = ['id' => $model, 'label' => $payload['label'] ?? $model, 'provider' => $provider, 'actions' => $this->actions($model)];
        }

        return array_values($choices);
    }

    /**
     * Les actions métier que le modèle publie (lire, écrire dans un dossier,
     * produire un livrable…). L'Agent en choisit une partie.
     *
     * @return list<array{name:string,label:string,description:string,read_only:bool,sensitive:bool}>
     */
    private function actions(string $model): array
    {
        try { $tools = $this->runtime->model($model)['tools'] ?? []; }
        catch (MissionException) { return []; }
        $actions = [];
        foreach ($tools as $name => $tool) {
            // The card says what the action does for the admin, in their language; the
            // tool's « description » is the instruction to the model, never shown (r31).
            $actions[] = ['name' => (string) $name, 'label' => (string) ($tool['label'] ?? $name),
                'description' => (string) ($tool['summary'] ?? self::summary((string) ($tool['handler'] ?? ''))),
                'read_only' => ($tool['read_only'] ?? false) === true, 'sensitive' => ($tool['sensitive'] ?? false) === true];
        }

        return $actions;
    }

    private static function summary(string $handler): string
    {
        return match ($handler) {
            'source' => __('Reads the documents chosen for the work.'),
            'folder_context' => __('Looks through the folder’s context and keeps its sources.'),
            'knowledge' => __('Searches the folder’s documents and quotes them.'),
            'composio' => __('Acts in a connected application.'),
            'work_system' => __('Writes in the work folder.'),
            'render_template' => __('Fills a document template.'),
            'sharepoint_folder' => __('Reads a SharePoint folder.'),
            'sharepoint_upload' => __('Saves a file to SharePoint.'),
            'media_models' => __('Lists the image, video and sound models it can use.'),
            'generate_image', 'generate_video', 'generate_voice', 'generate_music' => __('Makes images, videos, voices or music with the Studios.'),
            'mount_takes', 'render_timeline', 'read_timeline', 'review_cut' => __('Edits the takes into a film and checks the cut.'),
            'keep_output' => __('Keeps a finished take in the library.'),
            'read_work' => __('Reads what an earlier work produced.'),
            'render_card' => __('Makes a title or text card.'),
            'choose_tier', 'estimate_production' => __('Estimates the cost and level of a production.'),
            default => '',
        };
    }
}
