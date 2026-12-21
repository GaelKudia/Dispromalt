<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mouvements de caisse : argent de la comptabilité marqué « hors caisse », sans effet sur le solde de la caisse';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mouvement_caisse ADD hors_caisse TINYINT(1) DEFAULT 0 NOT NULL');

        // Sorties : la provenance, écrite par l'application, dit qui a payé.
        $this->addSql("UPDATE mouvement_caisse SET hors_caisse = 1
            WHERE type = 'SORTIE' AND (provenance LIKE 'Décaissement compta%' OR provenance LIKE 'Décaissement direct compta%')");

        // Entrées : saisies par la comptabilité (et non par un caissier).
        $this->addSql("UPDATE mouvement_caisse m JOIN user u ON u.id = m.effectue_par_id SET m.hors_caisse = 1
            WHERE m.type = 'ENTREE' AND u.roles LIKE '%COMPTA%' AND u.roles NOT LIKE '%ROLE_CAISSIER%'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mouvement_caisse DROP hors_caisse');
    }
}
