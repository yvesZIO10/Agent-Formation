<?php

declare(strict_types=1);

use Agent\Infrastructure\AgentModuleBootstrapper;
use Billing\Infrastructure\BillingModuleBootstrapper;
use Conversation\Infrastructure\ConversationModuleBootstrapper;
use File\Infrastructure\FileModuleBootstrapper;
use Option\Infrastructure\OptionModuleBootstrapper;
use Shared\Infrastructure\Bootstrappers\ConsoleBootstrapper;
use Shared\Infrastructure\Bootstrappers\DoctrineBootstrapper;
use Shared\Infrastructure\Bootstrappers\FileSystemBootstrapper;
use Shared\Infrastructure\Bootstrappers\MailerBootstrapper;
use Shared\Infrastructure\Bootstrappers\PreferencesBootstrapper;
use Shared\Infrastructure\Bootstrappers\RoutingBootstrapper;
use User\Infrastructure\UserModuleBootstrapper;
use Workspace\Infrastructure\WorkspaceModuleBootstrapper;

return [
    FileSystemBootstrapper::class,
    DoctrineBootstrapper::class,

    WorkspaceModuleBootstrapper::class,
    OptionModuleBootstrapper::class,
    UserModuleBootstrapper::class,
    BillingModuleBootstrapper::class,
    ConversationModuleBootstrapper::class,
    AgentModuleBootstrapper::class,
    FileModuleBootstrapper::class,

    ConsoleBootstrapper::class,
    RoutingBootstrapper::class,
    MailerBootstrapper::class,

    PreferencesBootstrapper::class,
];
