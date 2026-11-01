<?php

declare(strict_types=1);

use Doctrine\DBAL\Tools\Console\Command\RunSqlCommand;
use Doctrine\ORM\Tools\Console\Command as ORMCommand;
use Doctrine\Migrations\Tools\Console\Command as MigrationsCommand;
use Presentation\Commands;

return [
    'app:missions:diagnostics' => \AgentWork\Infrastructure\Commands\MissionDiagnosticsCommand::class,
    'app:missions:events' => \AgentWork\Infrastructure\Commands\CollectMissionEventsCommand::class,
    'app:missions:renders' => \AgentWork\Infrastructure\Commands\RenderEditsCommand::class,
    'app:missions:costs' => \AgentWork\Infrastructure\Commands\MissionCostsCommand::class,
    // Doctrine DBAL Commands
    'dbal:run-sql' => RunSqlCommand::class,

    // Doctrine ORM Commands
    'orm:clear-cache:region:collection' => ORMCommand\ClearCache\CollectionRegionCommand::class,
    'orm:clear-cache:region:entity' => ORMCommand\ClearCache\EntityRegionCommand::class,
    'orm:clear-cache:metadata' => ORMCommand\ClearCache\MetadataCommand::class,
    'orm:clear-cache:query' => ORMCommand\ClearCache\QueryCommand::class,
    'orm:clear-cache:region:query' => ORMCommand\ClearCache\QueryRegionCommand::class,
    'orm:clear-cache:result' => ORMCommand\ClearCache\ResultCommand::class,
    'orm:schema-tool:create' => ORMCommand\SchemaTool\CreateCommand::class,
    'orm:schema-tool:update' => ORMCommand\SchemaTool\UpdateCommand::class,
    'orm:schema-tool:drop' => ORMCommand\SchemaTool\DropCommand::class,
    'orm:generate-proxies' => ORMCommand\GenerateProxiesCommand::class,
    'orm:run-dql' => ORMCommand\RunDqlCommand::class,
    'orm:validate-schema' => ORMCommand\ValidateSchemaCommand::class,
    'orm:info' => ORMCommand\InfoCommand::class,
    'orm:mapping:describe' => ORMCommand\MappingDescribeCommand::class,

    // Doctrine Migrations Commands
    'migrations:current' => MigrationsCommand\CurrentCommand::class,
    'migrations:diff' => MigrationsCommand\DiffCommand::class,
    'migrations:dump-schema' => MigrationsCommand\DumpSchemaCommand::class,
    'migrations:execute' => MigrationsCommand\ExecuteCommand::class,
    'migrations:generate' => MigrationsCommand\GenerateCommand::class,
    'migrations:latest' => MigrationsCommand\LatestCommand::class,
    'migrations:list' => MigrationsCommand\ListCommand::class,
    'migrations:migrate' => MigrationsCommand\MigrateCommand::class,
    'migrations:rollup' => MigrationsCommand\RollupCommand::class,
    'migrations:status' => MigrationsCommand\StatusCommand::class,
    'migrations:sync-metadata-storage' => MigrationsCommand\SyncMetadataCommand::class,
    'migrations:up-to-date' => MigrationsCommand\UpToDateCommand::class,
    'migrations:version' => MigrationsCommand\VersionCommand::class,

    // Application Commands
    'app:missions:dispatch' => \AgentWork\Infrastructure\Commands\DispatchMissionsCommand::class,
    'app:missions:operations' => \AgentWork\Infrastructure\Commands\MissionOperationsCommand::class,
    'app:models:retire' => Commands\RetireModelsCommand::class,
    'app:ops:alert' => Commands\AlertOperatorsCommand::class,
    // Off-site copy of the backups (US-080, C2-07, C2-08): scripts/backup/lib.sh calls it.
    'app:backup:vault' => Commands\BackupVaultCommand::class,
    'app:access:audit' => Commands\AuditAccessCommand::class,
    'app:access:purge-trash' => Commands\PurgeAccessTrashCommand::class,
    'app:access:rebuild-folder-closure' => Commands\RebuildFolderClosureCommand::class,
    'app:access:reconcile-links' => Commands\ReconcileAccessLinksCommand::class,
    'app:import:seeds' => Commands\ImportSeedsCommand::class,
    // Kept: the installer and existing deployment scripts call this name.
    'app:import:presets' => Commands\ImportSeedsCommand::class,
    'app:sync:style-catalog' => Commands\SyncStyleCatalogCommand::class,
    'app:sync:fal-pricing' => Commands\SyncFalPricingCommand::class,
    'app:make:module' => Commands\MakeModuleCommand::class,
    'app:locale:extract' => Commands\ExtractLocaleMessagesCommand::class,
    'app:locale:translate' => Commands\TranslateLocaleMessagesCommand::class,
    'app:locale:build' => Commands\BuildLocaleAssetsCommand::class,
    'app:cache:warm' => Commands\WarmCacheCommand::class,
    'app:migrate:private-files' => Commands\MigratePrivateFilesCommand::class,
    'app:microsoft:process-import' => Commands\ProcessSharePointImportCommand::class,
    'app:microsoft:prepare-local' => Commands\PrepareMicrosoftLocalValidationCommand::class,
    'app:privacy:erasure' => Commands\PrivacyErasureCommand::class,
    'app:privacy:legal-hold' => Commands\PrivacyLegalHoldCommand::class,
    'app:rag:reconcile' => Commands\ReconcileManagedRagOperationsCommand::class,
    'app:rag:purge-local-sharepoint' => Commands\PurgeLocalSharePointArtifactsCommand::class,
    'app:rag:smoke-test' => Commands\ManagedRagSmokeTestCommand::class,
    'app:rag:verify-connection' => Commands\VerifyManagedRagConnectionCommand::class,
    'app:security:migrate-byok' => Commands\MigrateByokSecretsCommand::class,
    'app:security:encrypt-option-secrets' => Commands\EncryptOptionSecretsCommand::class,
    'app:security:encrypt-model-registry' => Commands\EncryptModelRegistrySecretsCommand::class,
    'app:security:sweep-luma-inputs' => Commands\SweepLumaTemporaryInputsCommand::class,
    'app:security:verify-audit-log' => Commands\VerifySecurityAuditCommand::class,
    'app:update' => Commands\UpdateCommand::class,
    'app:work-folder:index-context' => Commands\IndexWorkFolderContextCommand::class,
    'app:watch:refresh-excerpts' => Commands\RefreshWatchExcerptsCommand::class,
    'app:watch:schedule' => Commands\ScheduleWatchesCommand::class,
    'app:generate-key' => Commands\GenerateKeyCommand::class,
];
