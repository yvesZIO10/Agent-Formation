<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Billing\Application\Commands\ReadPlanCommand;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Infrastructure\PlanConfig\PlanConfigExtensionInterface;
use Presentation\Resources\Admin\Api\PlanResource;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Collections\ServiceCollectionInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;

#[Route(path: '/plans/[uuid:id]', method: RequestMethod::GET)]
#[Route(path: '/plans/new', method: RequestMethod::GET)]
#[Route(path: '/plans/[duplicate:isdup]/[uuid:id]', method: RequestMethod::GET)]
class PlanRequestHandler extends AbstractAdminViewRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ServiceCollectionInterface $services,
        private ?\AgentWork\Infrastructure\RuntimeProfile $agentProfile = null,
    ) {}

    /**
     * @param ServerRequestInterface $request 
     * @return ResponseInterface 
     * @throws NoHandlerFoundException 
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');

        $data = [];

        if ($id) {
            $cmd = new ReadPlanCommand($id);

            try {
                $plan = $this->dispatcher->dispatch($cmd);
            } catch (PlanNotFoundException $th) {
                return new RedirectResponse('/admin/plans');
            }

            $data['plan'] = new PlanResource($plan);
            $data['is_duplicate'] = (bool) $request->getAttribute('isdup');
        }

        $data['extensions'] = $this->services->ofType(PlanConfigExtensionInterface::class);

        // Les modèles des capacités d'agent publiées : ils ne sont pas dans le
        // registre du chat, mais un forfait doit pouvoir les accorder ou non.
        $data['agent_models'] = [];
        foreach ($this->agentProfile?->catalogue() ?? [] as $model) {
            try {
                $profile = $this->agentProfile->model($model);
                $data['agent_models'][] = ['key' => $model, 'label' => (string) ($profile['label'] ?? $model)];
            } catch (\AgentWork\Domain\MissionException) {
                // Une capacité qui ne se publie plus n'est pas proposée.
            }
        }

        return new ViewResponse(
            '/templates/admin/plan.twig',
            $data
        );
    }
}
