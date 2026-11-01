<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use AgentWork\Application\RoutineTemplates;
use AgentWork\Domain\MissionException;
use Easy\Http\Message\{RequestMethod, StatusCode};
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\{ResponseInterface, ServerRequestInterface};
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** Les modèles de routine que l'admin prépare pour l'onglet « Modèles ». */
#[Route('/routine-templates', RequestMethod::GET)]
#[Route('/routine-templates', RequestMethod::POST)]
#[Route('/routine-templates/[uuid:id]', RequestMethod::POST)]
#[Route('/routine-templates/[uuid:id]/archive', RequestMethod::POST)]
final class RoutineTemplatesRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(private RoutineTemplates $templates, private ?\Composio\Application\ComposioToolkits $toolkits = null, private ?\Composio\Infrastructure\Http\ComposioToolkitDirectory $directory = null) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $user = $request->getAttribute(UserEntity::class);
            if (!$user instanceof UserEntity) { throw new MissionException('authentication_required', 401); }
            $id = $request->getAttribute('id');
            if ($request->getMethod() === 'GET') {
                // Les outils Composio ouverts, sans passer par le catalogue des moteurs (qui interroge les fournisseurs).
                $connectors = array_map(fn (string $slug) => ['id' => $slug, 'label' => $this->toolkits->label($slug), 'logo' => $this->toolkits->logo($slug) ?? $this->directory?->describe($slug)['logo']], $this->toolkits?->available() ?? []);
                return new JsonResponse(['data' => $this->templates->all(true), 'icons' => RoutineTemplates::ICONS, 'connectors' => $connectors], headers: ['Cache-Control' => 'private, no-store']);
            }
            if ($id && str_ends_with($request->getUri()->getPath(), '/archive')) { return new JsonResponse($this->templates->archive($user, $id)); }
            $input = json_decode((string) $request->getBody(), true);
            $key = trim($request->getHeaderLine('Idempotency-Key'));
            if (!$id && !preg_match('/^[A-Za-z0-9_.:-]{8,128}$/D', $key)) { throw new MissionException('idempotency_key_required', 422); }

            return new JsonResponse($this->templates->save($user, is_array($input) ? $input : [], $key, $id ?: null));
        } catch (MissionException $error) {
            return new JsonResponse(['code' => $error->reason, 'message' => $error->reason], StatusCode::from($error->httpStatus));
        }
    }
}
