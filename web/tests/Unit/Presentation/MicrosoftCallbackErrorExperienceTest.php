<?php
declare(strict_types=1);
namespace Tests\Unit\Presentation;
use PHPUnit\Framework\TestCase;
use Laminas\Diactoros\ServerRequest;
use Presentation\RequestHandlers\LoginViewRequestHandler;
use Presentation\RequestHandlers\AuthCallbackRequestHandler;
use Presentation\Cookies\OAuthTransactionCookie;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\IdentityProviderFactoryInterface;
use User\Infrastructure\SSO\IdentityProviderInterface;
use User\Infrastructure\SSO\OAuthTransaction;
use User\Infrastructure\SSO\OAuthTransactionStore;
use User\Infrastructure\SSO\Exceptions\AccountLinkRequiresReauthenticationException;
use Shared\Infrastructure\IpService;
final class MicrosoftCallbackErrorExperienceTest extends TestCase
{
    public function testCollisionSurvivesAuthenticatedLoginRedirectAndClearsTransaction(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $transaction = new OAuthTransaction(str_repeat('s',43),'microsoft',str_repeat('v',86),str_repeat('c',43),str_repeat('n',43),str_repeat('b',43),new \DateTimeImmutable('+10 minutes'),OAuthTransaction::INTENT_LINK,$user->getId());
        $provider=$this->createMock(IdentityProviderInterface::class);
        $provider->method('supportsAccountLinking')->willReturn(true);
        $provider->expects(self::once())->method('getUser')->willThrowException(new AccountLinkRequiresReauthenticationException());
        $factory=$this->createMock(IdentityProviderFactoryInterface::class);
        $factory->method('getIdentityProvider')->willReturn($provider);
        $store=$this->createMock(OAuthTransactionStore::class);
        $store->expects(self::once())->method('consume')->willReturn($transaction);
        $request=(new ServerRequest())->withAttribute('provider','microsoft')->withAttribute(UserEntity::class,$user)
            ->withQueryParams(['state'=>$transaction->state,'code'=>'fixture'])
            ->withCookieParams([(string)env('COOKIE_PREFIX','').OAuthTransactionCookie::nameForState($transaction->state)=>$transaction->browserBinding]);
        $response=(new AuthCallbackRequestHandler($factory,$store,$this->createMock(IpService::class)))->handle($request);
        self::assertStringContainsString('reason=account_already_linked',$response->getHeaderLine('Location'));
        self::assertStringContainsString('Max-Age=0',$response->getHeaderLine('Set-Cookie'));
        parse_str((string)parse_url($response->getHeaderLine('Location'),PHP_URL_QUERY),$query);
        $redirect=(new LoginViewRequestHandler($factory))->handle($request->withQueryParams($query));
        self::assertSame('/app/account?error=sso&reason=account_already_linked',$redirect->getHeaderLine('Location'));
    }
    public function testUntrustedReasonIsNotReflected(): void
    {
        [$user]=Fixtures::userAndWorkspace();
        $handler=new LoginViewRequestHandler($this->createMock(IdentityProviderFactoryInterface::class));
        $response=$handler->handle((new ServerRequest())->withAttribute(UserEntity::class,$user)->withQueryParams(['error'=>'sso','reason'=>['untrusted']]));
        self::assertSame('/app/account?error=sso&reason=connection_failed',$response->getHeaderLine('Location'));
    }
    public function testNormalAuthenticatedLoginStillOpensDashboard(): void
    {
        [$user]=Fixtures::userAndWorkspace();
        $handler=new LoginViewRequestHandler($this->createMock(IdentityProviderFactoryInterface::class));
        self::assertSame('/app',$handler->handle((new ServerRequest())->withAttribute(UserEntity::class,$user))->getHeaderLine('Location'));
    }
}