<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lot 6, palier 7, PR 3 : les modèles par défaut. Un texte de l'attestation ou des relances qu'une entreprise n'a
 * pas changé est vide : il suit le modèle de la plateforme, que le super-admin règle. Les textes égaux au modèle
 * fourni jusqu'ici sont vidés, pour suivre désormais celui de la plateforme.
 */
final class Version20261117200000 extends AbstractMigration
{
    private const CERTIFICATE = ['title' => 'Attestation de réussite', 'sentence' => 'a suivi avec succès', 'signer_name' => '', 'signer_role' => ''];

    private const REMINDERS = [
        'subject_before' => 'Rappel : {formation}, à terminer avant le {échéance}',
        'body_before' => "Bonjour {prénom},\n\nL'échéance de {formation} approche : elle est à terminer avant le {échéance} inclus.\n\nVous pouvez reprendre là où vous en étiez.",
        'subject_after' => 'En retard : {formation}',
        'body_after' => "Bonjour {prénom},\n\nL'échéance de {formation} était le {échéance}. Il est encore temps de la terminer.",
    ];

    public function getDescription(): string
    {
        return "Les textes de l'attestation et des relances suivent le modèle de la plateforme tant qu'ils ne sont pas changés.";
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE certificate_template MODIFY title VARCHAR(120) DEFAULT NULL, MODIFY sentence VARCHAR(255) DEFAULT NULL, MODIFY signer_name VARCHAR(120) DEFAULT NULL, MODIFY signer_role VARCHAR(120) DEFAULT NULL');
        $this->addSql('ALTER TABLE reminder_rule MODIFY subject_before VARCHAR(255) DEFAULT NULL, MODIFY body_before TEXT DEFAULT NULL, MODIFY subject_after VARCHAR(255) DEFAULT NULL, MODIFY body_after TEXT DEFAULT NULL');
        foreach (self::CERTIFICATE as $column => $text) {
            $this->addSql("UPDATE certificate_template SET {$column} = NULL WHERE {$column} = ?", [$text]);
        }
        foreach (self::REMINDERS as $column => $text) {
            $this->addSql("UPDATE reminder_rule SET {$column} = NULL WHERE {$column} = ?", [$text]);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::CERTIFICATE as $column => $text) {
            $this->addSql("UPDATE certificate_template SET {$column} = ? WHERE {$column} IS NULL", [$text]);
        }
        foreach (self::REMINDERS as $column => $text) {
            $this->addSql("UPDATE reminder_rule SET {$column} = ? WHERE {$column} IS NULL", [$text]);
        }
        $this->addSql('ALTER TABLE certificate_template MODIFY title VARCHAR(120) NOT NULL, MODIFY sentence VARCHAR(255) NOT NULL, MODIFY signer_name VARCHAR(120) NOT NULL, MODIFY signer_role VARCHAR(120) NOT NULL');
        $this->addSql('ALTER TABLE reminder_rule MODIFY subject_before VARCHAR(255) NOT NULL, MODIFY body_before TEXT NOT NULL, MODIFY subject_after VARCHAR(255) NOT NULL, MODIFY body_after TEXT NOT NULL');
    }
}
