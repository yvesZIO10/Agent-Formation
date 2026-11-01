<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use Laminas\Diactoros\ServerRequest;
use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\Installation\UsersApi;
use Presentation\Validation\ValidationException;
use Presentation\Validation\Validator;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Somnambulist\Components\Validation\Factory;

/** Relecture du 15/10 : l'installateur créait un administrateur sans règle de mot de passe. */
final class InstallerAdminPasswordTest extends TestCase
{
    public function testTheFirstAdministratorCannotUseACommonPassword(): void
    {
        $dispatcher = $this->createMock(Dispatcher::class);
        $dispatcher->expects(self::never())->method('dispatch');
        $request = (new ServerRequest([], [], '/install/users', 'POST'))->withParsedBody((object) [
            'email' => 'admin@example.test', 'first_name' => 'Ada', 'last_name' => 'Admin', 'password' => 'password1234',
        ]);

        $this->expectException(ValidationException::class);
        (new UsersApi($dispatcher, new Validator(new Factory())))->handle($request);
    }
}
