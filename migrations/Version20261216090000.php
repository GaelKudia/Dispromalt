<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gestion des présences : salaire mensuel de l'agent et journal des corrections de la grille.
 */
final class Version20261216090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Gestion des présences : agent.salaire_mensuel et table modification_pointage';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE agent ADD salaire_mensuel NUMERIC(10, 2) DEFAULT NULL');
        $this->addSql("CREATE TABLE modification_pointage (id INT AUTO_INCREMENT NOT NULL, agent_id INT NOT NULL, par_id INT DEFAULT NULL, jour DATE NOT NULL COMMENT '(DC2Type:date_immutable)', ancien_statut VARCHAR(1) DEFAULT NULL, nouveau_statut VARCHAR(1) DEFAULT NULL, le DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_3A159A6C3414710B (agent_id), INDEX IDX_3A159A6C468486AA (par_id), INDEX idx_modif_pointage_jour (jour), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE modification_pointage ADD CONSTRAINT FK_3A159A6C3414710B FOREIGN KEY (agent_id) REFERENCES agent (id)');
        $this->addSql('ALTER TABLE modification_pointage ADD CONSTRAINT FK_3A159A6C468486AA FOREIGN KEY (par_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE modification_pointage DROP FOREIGN KEY FK_3A159A6C3414710B');
        $this->addSql('ALTER TABLE modification_pointage DROP FOREIGN KEY FK_3A159A6C468486AA');
        $this->addSql('DROP TABLE modification_pointage');
        $this->addSql('ALTER TABLE agent DROP salaire_mensuel');
    }
}
