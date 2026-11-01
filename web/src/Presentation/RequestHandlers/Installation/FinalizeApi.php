<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Installation;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Menv\Env;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/finalize', method: RequestMethod::POST)]
class FinalizeApi extends InstallationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        #[Inject('config.dirs.root')]
        private string $rootDir
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->completeInstallation();

        return new EmptyResponse();
    }

    private function completeInstallation(): void
    {
        $schemaManager = $this->em->getConnection()->createSchemaManager();
        foreach ($schemaManager->listTableNames() as $table) {
            if (str_ends_with($table, '_bkp')) {
                $schemaManager->dropTable($table);
            }
        }

        $env = new Env($this->rootDir . '/.env');
        $env
            ->set('ENVIRONMENT', 'prod')
            ->set('DEBUG', false)
            ->set('CACHE', true)
            ->save();
    }
}
