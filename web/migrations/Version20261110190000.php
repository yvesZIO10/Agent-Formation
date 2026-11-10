<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * La facturation par sièges, comme Claude Team (décision du 10/11) : un prix
 * par siège Créateur et par siège Apprenant, les sièges achetés sur
 * l'abonnement, les baisses qui attendent le renouvellement, et les sièges
 * d'une commande. Les plans d'exemple passent aux sièges, toujours marqués
 * PROVISOIRE : le fondateur fixe les prix dans le super-admin.
 */
final class Version20261110190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Facturation par sièges : prix par siège, sièges de l\'abonnement et des commandes.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan ADD learner_seat_price INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE plan_snapshot ADD learner_seat_price INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE subscription ADD creator_seats INT DEFAULT NULL, ADD learner_seats INT DEFAULT NULL, ADD next_creator_seats INT DEFAULT NULL, ADD next_learner_seats INT DEFAULT NULL');
        $this->addSql("ALTER TABLE `order` ADD kind VARCHAR(16) DEFAULT 'subscribe' NOT NULL, ADD creator_seats INT DEFAULT 1 NOT NULL, ADD learner_seats INT DEFAULT 0 NOT NULL, ADD subtotal INT DEFAULT 0 NOT NULL");
        $this->addSql('UPDATE `order` o JOIN plan_snapshot p ON p.id = o.plan_snapshot_id SET o.subtotal = p.price');

        // Les exemples : un plan mensuel et un plan annuel par sièges, 150 sièges au plus (propriétaire compris).
        foreach (
            [
                ['11111111000040008000000000000001', '22222222000040008000000000000001', 'Équipe mensuel', 'monthly', 25000, 2000, 1, 1],
                ['11111111000040008000000000000002', '22222222000040008000000000000002', 'Équipe annuel', 'yearly', 250000, 20000, 2, 1],
                ['11111111000040008000000000000003', '22222222000040008000000000000003', 'Entreprise (retiré)', 'monthly', 200000, 0, 3, 0],
            ] as [$plan, $snapshot, $title, $cycle, $price, $learner, $rank, $status]
        ) {
            $set = sprintf(
                "title = 'PROVISOIRE - %s', description = 'Plan exemple provisoire, par sièges : prix à fixer par le fondateur.',"
                . " billing_cycle = '%s', price = %d, learner_seat_price = %d, member_cap = 149,"
                . ' storage_cap_bytes = %d, video_minutes_cap = 300',
                $title,
                $cycle,
                $price,
                $learner,
                50 * 1073741824,
            );
            $this->addSql("UPDATE plan SET $set, superiority = $rank, status = $status WHERE id = UNHEX('$plan')");
            $this->addSql("UPDATE plan_snapshot SET $set WHERE id = UNHEX('$snapshot')");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plan DROP learner_seat_price');
        $this->addSql('ALTER TABLE plan_snapshot DROP learner_seat_price');
        $this->addSql('ALTER TABLE subscription DROP creator_seats, DROP learner_seats, DROP next_creator_seats, DROP next_learner_seats');
        $this->addSql('ALTER TABLE `order` DROP kind, DROP creator_seats, DROP learner_seats, DROP subtotal');
    }
}
