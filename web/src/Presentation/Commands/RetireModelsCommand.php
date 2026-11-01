<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Ai\Domain\Services\RetiredModelPolicy;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** No generation, deletion of media, or rewriting of billing history. */
final class RetireModelsCommand extends Command
{
    public function __construct(private ModelRegistry $registry, private EntityManagerInterface $em)
    {
        parent::__construct('app:models:retire');
    }

    protected function configure(): void
    {
        $this->setDescription('Retire les modèles dépréciés des configurations et des forfaits.')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Appliquer ; sans cette option, afficher le bilan seulement.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $db = $this->em->getConnection();
        $apply = (bool) $input->getOption('apply');
        $allowed = [];
        foreach ($this->registry['directory'] as $service) {
            foreach ($service['models'] as $model) {
                $allowed[$model['key']] = true;
            }
        }
        $changes = [];
        foreach (['plan', 'plan_snapshot', 'chatbot', 'watch'] as $table) {
            foreach ($db->fetchAllAssociative('SELECT id, config FROM ' . $table) as $row) {
                $before = json_decode($row['config'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
                if (!is_array($before)) {
                    continue;
                }
                $after = RetiredModelPolicy::cleanConfiguration($before);
                if (in_array($table, ['plan', 'plan_snapshot'], true) && is_array($after['models'] ?? null)) {
                    // A grant for an absent catalogue key cannot grant a usable model.
                    $after['models'] = array_intersect_key($after['models'], $allowed);
                }
                if ($before !== $after) {
                    $changes[] = [$table, 'config', $row['id'], $row['config'], json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
                }
            }
        }
        foreach (['assistant' => 'model', 'preset' => 'default_model'] as $table => $column) {
            foreach ($db->fetchAllAssociative('SELECT id, ' . $column . ' AS model FROM ' . $table) as $row) {
                if (RetiredModelPolicy::isRetired($row['model'])) {
                    $changes[] = [$table, $column, $row['id'], $row['model'], null];
                }
            }
        }
        foreach ($db->fetchAllAssociative('SELECT id, model, status FROM voice WHERE status = 1') as $row) {
            if (RetiredModelPolicy::isRetired($row['model'])) {
                $changes[] = ['voice', 'status', $row['id'], $row['status'], 0];
            }
        }
        foreach ($db->fetchAllAssociative("SELECT id, `key`, value FROM `option` WHERE `key` IN ('credit_rate', 'features') OR `key` LIKE '%model%'") as $row) {
            $value = $row['value'];
            $data = json_decode($value ?? 'null', true);
            if (is_array($data)) {
                $after = RetiredModelPolicy::cleanConfiguration($data);
                if ($row['key'] === 'credit_rate') {
                    foreach (array_keys($after) as $key) {
                        $model = preg_replace('/-(input|output|image|sd|hd)$/', '', (string) $key);
                        if (RetiredModelPolicy::isRetired($model)) {
                            unset($after[$key]);
                        }
                    }
                }
                if ($data !== $after) {
                    $changes[] = ['option', 'value', $row['id'], $value, json_encode($after, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
                }
            } elseif (RetiredModelPolicy::isRetired($value)) {
                $changes[] = ['option', 'value', $row['id'], $value, null];
            }
        }
        $counts = [];
        foreach ($changes as [$table]) {
            $counts[$table] = ($counts[$table] ?? 0) + 1;
        }
        $output->writeln(json_encode(['apply' => $apply, 'rows' => $counts, 'total' => count($changes)], JSON_THROW_ON_ERROR));
        if (!$apply) {
            return Command::SUCCESS;
        }
        $db->beginTransaction();
        try {
            foreach ($changes as [$table, $column, $id, $before, $after]) {
                $affected = $db->executeStatement(
                    'UPDATE ' . $db->quoteIdentifier($table) . ' SET ' . $db->quoteIdentifier($column) . ' = ? WHERE id = ? AND ' . $db->quoteIdentifier($column) . ' = ?',
                    [$after, $id, $before],
                );
                if ($affected !== 1) {
                    throw new RuntimeException('Une configuration a changé pendant le nettoyage ; relancez le bilan.');
                }
            }
            // Standard atomic/encrypted registry persistence; never emit secrets.
            $this->registry->save();
            $db->commit();
        } catch (Throwable $error) {
            $db->rollBack();
            throw $error;
        }
        $output->writeln('Retrait appliqué. Médias et historique conservés.');
        return Command::SUCCESS;
    }
}
