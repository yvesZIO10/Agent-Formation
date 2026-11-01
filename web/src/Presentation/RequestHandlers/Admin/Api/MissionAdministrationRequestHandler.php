<?php
declare(strict_types=1);
namespace Presentation\RequestHandlers\Admin\Api;
use AgentWork\Application\MissionAdministration;
use AgentWork\Domain\MissionException;
use Easy\Router\Attributes\Route;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
#[Route('/missions/claude', RequestMethod::POST)]
#[Route('/missions', RequestMethod::GET)]
#[Route('/missions/privacy', RequestMethod::GET)]
#[Route('/missions/retention', RequestMethod::GET)]
#[Route('/missions/[uuid:missionId]', RequestMethod::GET)]
#[Route('/missions/[profiles|profile-preview|profile-verification|components|operations|privacy|retention|vaults:action]', RequestMethod::POST)]
final class MissionAdministrationRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private MissionAdministration $administration, private \AgentWork\Application\MissionPrivacyReviews $privacy, private \AgentWork\Application\MissionRetentionPolicies $retention, private \AgentWork\Application\MissionVaultOperations $vaults, private \AgentWork\Application\RuntimeComponents $components, private ?\AgentWork\Application\ClaudeAdministration $claude = null, private ?\AgentWork\Application\AgentDefinitions $agents = null) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $user = $request->getAttribute(UserEntity::class);
            if ($request->getMethod() === 'GET' && str_ends_with($request->getUri()->getPath(), '/retention')) { return new JsonResponse($this->retention->current($user), headers: ['Cache-Control' => 'private, no-store']); }
            if ($request->getMethod() === 'GET' && str_ends_with($request->getUri()->getPath(), '/privacy')) { return new JsonResponse(['data' => $this->privacy->pending($user), 'cleanup_jobs' => $this->privacy->cleanupIssues($user)], headers: ['Cache-Control' => 'private, no-store']); }
            if ($request->getMethod() === 'GET') { return new JsonResponse($request->getAttribute('missionId') ? $this->administration->inspect($user, $request->getAttribute('missionId')) : $this->administration->overview($user, ($request->getQueryParams()['refresh'] ?? null) === '1')); }
            $key = $request->getHeaderLine('Idempotency-Key');
            if (!preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }
            $input = json_decode(json_encode($request->getParsedBody()), true) ?? [];
            if (str_ends_with($request->getUri()->getPath(), '/claude')) { if (!$this->claude) { throw new MissionException('provider_adapter_unavailable'); } return new JsonResponse($this->claude->operate($user, $input, $key), headers: ['Cache-Control' => 'private, no-store']); }
            if ($request->getAttribute('action') === 'vaults') { return new JsonResponse($this->vaults->request($user, $input, $key)); }
            if ($request->getAttribute('action') === 'components') { return new JsonResponse($this->components->change($user, $input, $key)); }
            if ($request->getAttribute('action') === 'retention') { return new JsonResponse(isset($input['resource_id']) ? $this->retention->adopt($user, $input, $key) : $this->retention->publish($user, $input, $key)); }
            if ($request->getAttribute('action') === 'privacy') { return new JsonResponse(isset($input['retry_job_id']) ? $this->privacy->retryCleanup($user, (string) $input['retry_job_id'], $key) : $this->privacy->decide($user, $input, $key)); }
            if ($request->getAttribute('action') === 'profile-preview') { return new JsonResponse($this->administration->previewProfile($user, $input)); }
            if ($request->getAttribute('action') === 'profile-verification') { return new JsonResponse($this->administration->verifyProfile($user, $input, $key)); }
            if ($request->getAttribute('action') === 'profiles') {
                $published = $this->administration->publishProfile($user, $input, $key);
                // Ses Agents reprennent aussitôt le profil publié, sinon leurs routines s'arrêtent (t07, 30/09).
                $published['agents'] = $this->agents?->republishModel($user, (string) $published['payload']['model'], 'profile:' . $published['id']);
                return new JsonResponse($published);
            }
            return new JsonResponse($this->administration->operate($user, $input, $key));
        } catch (MissionException $error) { return new JsonResponse(['code' => $error->reason, 'message' => $error->reason], StatusCode::from($error->httpStatus)); }
    }
}
