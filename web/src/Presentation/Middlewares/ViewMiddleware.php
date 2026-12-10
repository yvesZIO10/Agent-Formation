<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Easy\Container\Attributes\Inject;
use Option\Application\OptionViewDataSanitizer;
use Option\Infrastructure\OptionResolver;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\RequestHandlers\Admin\AbstractAdminRequestHandler;
use Presentation\RequestHandlers\App\AppView;
use Presentation\Resources\Api\UserResource;
use Presentation\Resources\Api\WorkspaceResource;
use Presentation\Resources\CurrencyResource;
use Presentation\Resources\Shell\UserShellResource;
use Presentation\Resources\Shell\WorkspaceSelectorResource;
use Presentation\Resources\Shell\WorkspaceShellResource;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Config\Config;
use Shared\Infrastructure\Helpers\AssetHelper;
use Shared\Infrastructure\I18n\LocaleSettings;
use Shared\Infrastructure\Navigation\Registry;
use Shared\Infrastructure\Performance\PerformanceRecorder;
use Twig\Environment;
use User\Domain\Entities\UserEntity;

class ViewMiddleware implements MiddlewareInterface
{
    /**
     * @param Environment $twig
     * @param StreamFactoryInterface $streamFactory
     * @return void
     */
    public function __construct(
        private Environment $twig,
        private StreamFactoryInterface $streamFactory,
        private OptionResolver $optionResolver,
        private OptionViewDataSanitizer $optionViewDataSanitizer,
        private Registry $navigation,
        private Config $config,
        private PerformanceRecorder $performance,
        private LocaleSettings $localeSettings,
        private WorkspaceAccessControl $ac,
        private AssetHelper $assets,
        #[Inject('version')]
        private string $version,
    ) {
    }

    /** @inheritDoc */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $resp = $handler->handle($request);

        if (!($resp instanceof ViewResponse)) {
            return $resp;
        }

        $user = $request->getAttribute(UserEntity::class);
        $optionViewData = $this->optionViewDataSanitizer->sanitize(
            $this->optionResolver->getOptionMap(),
            $user instanceof UserEntity ? (string) $user->getId() : null
        );

        $data = $resp->getData();
        $data = array_merge($data, $optionViewData['option_map']);
        $data = array_merge($data, [
            'config' => $this->config->all(),
            'intercom_user_hash' => $optionViewData['intercom_user_hash'],
        ]);

        if (
            $this->optionResolver->canResolve('option.site.is_secure')
            && $this->optionResolver->canResolve('option.site.domain')
        ) {
            $data['option']['site']['url'] =
                ($this->optionResolver->resolve('option.site.is_secure') ? 'https' : 'http')
                . '://' . $this->optionResolver->resolve('option.site.domain');
        }

        $data['version'] = $this->version;
        $data['environment'] = env('ENVIRONMENT');
        $data['nav'] = $this->navigation;

        $viewNamespace = $this->getViewNamespace($request);
        $data['view_namespace'] = $viewNamespace;

        $data['currency'] = new CurrencyResource(
            $this->optionResolver->resolve('option.billing.currency') ?: 'XOF'
        );

        // Signed in, with a company or as a buyer of the market place (lot 6, palier 6, PR 3).
        $data['signed_in'] = $user instanceof UserEntity;
        $data['buyer_only'] = $user instanceof UserEntity && $user->getCurrentWorkspace() === null;
        // A buyer has no company: the shop window draws their pages, not the shell.
        if ($user && $user->getCurrentWorkspace() !== null) {
            $userExtend = ['private', 'preferences'];
            $workspaceExtend = ['private'];
            $path = $request->getUri()->getPath();
            if (
                str_starts_with($path, '/app/account')
                || str_starts_with($path, '/app/settings')
            ) {
                $userExtend[] = 'profile';
                $userExtend[] = 'api_key';
            }
            if (str_starts_with($path, '/app/workspace')) {
                $userExtend[] = 'workspace';
            }
            if (
                str_starts_with($path, '/app/workspace')
                || str_starts_with($path, '/app/billing')
            ) {
                $workspaceExtend[] = 'user';
                if ($this->ac->canManageWorkspace($user, $user->getCurrentWorkspace())) {
                    $workspaceExtend[] = 'invitations';
                }
            }

            $data['user'] = new UserResource($user, $userExtend);
            $data['workspace'] = new WorkspaceResource(
                $user->getCurrentWorkspace(),
                $workspaceExtend,
            );
            $data['workspace_selector'] = new WorkspaceSelectorResource($user);
            $data['shell_state'] = [
                'user' => new UserShellResource($user),
                'workspace' => new WorkspaceShellResource($user->getCurrentWorkspace()),
                'workspaces' => $data['workspace_selector'],
            ];
            $data['page_state'] = [
                'user' => count($userExtend) > 2 ? $data['user'] : null,
                'workspace' => count($workspaceExtend) > 1 ? $data['workspace'] : null,
            ];
        }

        // LocaleSettings already carries the `name` alias older themes read.
        $data['locales'] = $this->localeSettings->all();
        $data['locale'] = $request->getAttribute('locale');
        $localeCode = is_array($data['locale'] ?? null)
            ? (string) ($data['locale']['code'] ?? 'fr-FR')
            : 'fr-FR';
        $rawPath = $request->getUri()->getPath();
        $logicalPath = preg_replace('#^/[a-z]{2}-[A-Z]{2}(?=/|$)#', '', $rawPath) ?: '/';
        $localeScope = ($logicalPath === '/app' || str_starts_with($logicalPath, '/app/') || $logicalPath === '/admin' || str_starts_with($logicalPath, '/admin/'))
            ? 'app'
            : 'public';
        $data['preload_modules'] = $this->assets->getPreloadModules('resources/assets/js/product/main.jsx');
        $data['preload_locale'] = $this->assets->getLocaleAssetUrl($localeCode, $localeScope);
        $data['is_recovery'] = str_contains($rawPath, '/recovery');

        $colors = ['accent', 'accent_content'];
        foreach ($colors as $color) {
            if (
                !isset($data['option']['color_scheme'][$color])
                || !$data['option']['color_scheme'][$color]
            ) {
                // Remove
                unset($data['option']['color_scheme'][$color]);
                continue;
            }

            // Convert hex to rgb as assoc array
            $data['option']['color_scheme'][$color] = [
                'hex' => $data['option']['color_scheme'][$color],
                'r' => hexdec(substr($data['option']['color_scheme'][$color], 1, 2)),
                'g' => hexdec(substr($data['option']['color_scheme'][$color], 3, 2)),
                'b' => hexdec(substr($data['option']['color_scheme'][$color], 5, 2)),
                'rgb' => implode(" ", sscanf($data['option']['color_scheme'][$color], '#%02x%02x%02x')),
            ];
        }

        $stream = $this->streamFactory->createStream();
        $stream->write($this->performance->measure(
            'twig.render',
            fn (): string => $this->twig->render(
                $resp->getTemplate(),
                $data
            ),
            [
                'route' => PerformanceRecorder::normalizeRoute($request->getUri()->getPath()),
                'template' => basename($resp->getTemplate()),
            ],
        ));

        return $resp->withBody($stream);
    }

    /**
     * @param ServerRequestInterface $request
     * @return null|string
     */
    private function getViewNamespace(ServerRequestInterface $request): ?string
    {
        $handler = $request->getAttribute(RequestHandlerInterface::class);

        if ($handler instanceof AppView) {
            return 'app';
        }

        if ($handler instanceof AbstractAdminRequestHandler) {
            return 'admin';
        }

        return null;
    }
}
