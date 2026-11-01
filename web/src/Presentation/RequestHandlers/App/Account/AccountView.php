<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App\Account;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Presentation\RequestHandlers\App\AppView;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\I18n\LocaleSettings;
use User\Domain\Entities\FederatedIdentityEntity;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;

/** The account page: profile, security and sign-in methods. */
#[Path('/account')]
#[Route(path: '/', method: RequestMethod::GET, priority: Priority::HIGH)]
class AccountView extends AppView implements
    RequestHandlerInterface
{
    public function __construct(
        private LocaleSettings $localeSettings,
        private EntityManagerInterface $entityManager,
        private IdentityProviderFactoryInterface $identityProviders,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $user = $request->getAttribute(UserEntity::class);

        return new ViewResponse(
            '/templates/app/account/connections.twig',
            [
                'locales' => $this->localeSettings->all(),
                'login_methods' => $user instanceof UserEntity
                    ? $this->loginMethods($user) : [],
            ]
        );
    }

    private function loginMethods(UserEntity $user): array
    {
        $linked = [];
        $repository = $this->entityManager->getRepository(FederatedIdentityEntity::class);
        foreach ($repository->findBy(['user' => $user]) as $identity) {
            if ($identity instanceof FederatedIdentityEntity) {
                $linked[$identity->getProvider()] = true;
            }
        }

        $methods = [];
        foreach ($this->identityProviders->listAll() as $key => $provider) {
            if (!$provider->supportsAccountLinking()) {
                continue;
            }
            $methods[] = [
                'key' => $key,
                'name' => $provider->getName(),
                'icon' => $provider->getIconSrc(),
                'linked' => isset($linked[$key]),
            ];
        }

        return $methods;
    }
}
