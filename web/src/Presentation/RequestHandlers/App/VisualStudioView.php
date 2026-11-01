<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Ai\Infrastructure\Services\CostCalculator;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Option\Infrastructure\OptionResolver;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Services\ModelRegistry;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/visual-studio', method: RequestMethod::GET)]
class VisualStudioView extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private ModelRegistry $registry,
        private OptionResolver $resolver,
        private CostCalculator $calc,

        #[Inject('option.features.visual_studio.is_enabled')]
        private bool $isVisualStudioEnabled = true,

        #[Inject('option.features.imagine.is_enabled')]
        private bool $isImagineEnabled = false,

        #[Inject('option.features.video.is_enabled')]
        private bool $isVideoEnabled = false,

        #[Inject('option.features.voiceover.is_enabled')]
        private bool $isVoiceoverEnabled = false,

        #[Inject('option.features.composer.is_enabled')]
        private bool $isComposerEnabled = false
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $visualStudioEnabled = $this->isVisualStudioAllowed($request);

        if (!$visualStudioEnabled) {
            return new RedirectResponse('/app');
        }

        $imageServices = $this->isImagineEnabled
            ? $this->getServices($request, 'image')
            : [];
        $videoServices = $this->isVideoEnabled
            ? $this->getServices($request, 'video')
            : [];
        $ttsServices = $this->isVoiceoverEnabled
            ? $this->getServices($request, 'tts')
            : [];
        $compositionServices = $this->isComposerEnabled
            ? $this->getServices($request, 'composition')
            : [];
        $audioServices = array_values(array_merge($ttsServices, $compositionServices));

        return new ViewResponse(
            '/templates/app/visual-studio.twig',
            [
                'capabilities' => $this->getCapabilities(
                    $request,
                    $imageServices,
                    $videoServices,
                    $audioServices,
                    $visualStudioEnabled
                ),
                'image_services' => $imageServices,
                'video_services' => $videoServices,
                'tts_services' => $audioServices,
            ]
        );
    }

    private function getCapabilities(
        ServerRequestInterface $request,
        array $imageServices,
        array $videoServices,
        array $ttsServices,
        bool $visualStudioEnabled
    ): array {
        return [
            'visual_studio' => [
                'enabled' => $visualStudioEnabled,
            ],
            'imagine' => [
                'enabled' => $this->isImagineEnabled,
                'default_model' => $this->getOption('option.features.imagine.default_model'),
                'granted_models' => $this->getGrantedModels($imageServices),
                'services_available' => count($imageServices) > 0,
            ],
            'video' => [
                'enabled' => $this->isVideoEnabled,
                'default_model' => $this->getOption('option.features.video.default_model'),
                'granted_models' => $this->getGrantedModels($videoServices),
                'services_available' => count($videoServices) > 0,
            ],
            'voiceover' => [
                'enabled' => $this->isVoiceoverEnabled || $this->isComposerEnabled,
                'default_model' => null,
                'granted_models' => $this->getGrantedModels($ttsServices),
                'services_available' => count($ttsServices) > 0,
            ],
        ];
    }

    private function isVisualStudioAllowed(ServerRequestInterface $request): bool
    {
        if (!$this->isVisualStudioEnabled) {
            return false;
        }

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        $sub = $ws->getSubscription();

        if (!$sub) {
            return true;
        }

        return $sub->getPlan()->getConfig()->visualStudio->isEnabled;
    }

    private function getOption(string $key): mixed
    {
        return $this->resolver->canResolve($key)
            ? $this->resolver->resolve($key)
            : null;
    }

    private function getGrantedModels(array $services): array
    {
        $models = [];

        foreach ($services as $service) {
            foreach ($service['models'] ?? [] as $model) {
                if ($model['granted'] ?? false) {
                    $models[] = $model['key'];
                }
            }
        }

        return array_values(array_unique($models));
    }

    private function getServices(ServerRequestInterface $request, string $type): array
    {
        $granted = [];

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);
        $sub = $ws->getSubscription();

        if ($sub) {
            $granted = $sub->getPlan()->getConfig()->models;
        }

        $services = [];
        foreach ($this->registry['directory'] as $service) {
            if (!$this->resolver->canResolve('option.' . $service['key'])) {
                continue;
            }

            $models = array_filter(
                $service['models'],
                fn($model) => $model['type'] === $type
                    && ($model['enabled'] ?? false)
            );

            array_walk(
                $models,
                function (&$model) use ($granted, $type) {
                    $opt = $type === 'image' ? CostCalculator::OUTPUT : null;
                    $model['unit'] = $model['rates'][0]['unit'] ?? null;
                    unset($model['rates']);
                    $model['granted'] = $granted === null || ($granted[$model['key']] ?? false);
                    $model['estimation'] = $this->calc->estimate($model['key'], $opt)->value;

                    // Un coût par palier de résolution ou de taille, quand le
                    // modèle en propose : l'estimation suit le réglage choisi.
                    $model['estimations'] = [];
                    foreach ($model['config']['params'] ?? [] as $param) {
                        if (!in_array($param['key'] ?? '', ['resolution', 'size', 'image_size', 'quality'], true)) {
                            continue;
                        }
                        foreach ($param['options'] ?? [] as $option) {
                            $value = (string) ($option['value'] ?? '');
                            if ($value === '') {
                                continue;
                            }
                            $model['estimations'][strtolower($value)] = $this->calc->estimate(
                                $model['key'],
                                $opt,
                                [$param['key'] => $value]
                            )->value;
                        }
                    }
                }
            );

            $models = array_values($models);

            if (count($models) === 0) {
                continue;
            }

            $service['models'] = $models;

            $accepted = ['key', 'name', 'icon', 'models'];
            $services[] = array_intersect_key($service, array_flip($accepted));
        }

        return $services;
    }
}
