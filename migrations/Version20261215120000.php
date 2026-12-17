<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gestion des présences (socle) : tables agent, pointage et jour_calendrier.
 * Aucune table existante n'est modifiée.
 */
final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Gestion des présences : tables agent, pointage et jour_calendrier';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE agent (id INT AUTO_INCREMENT NOT NULL, service_id INT DEFAULT NULL, user_id INT DEFAULT NULL, nom VARCHAR(150) NOT NULL, matricule VARCHAR(30) NOT NULL, fonction VARCHAR(100) DEFAULT NULL, mode_pointage VARCHAR(20) DEFAULT 'SMARTPHONE' NOT NULL, actif TINYINT(1) DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_268B9C9DED5CA9E6 (service_id), UNIQUE INDEX UNIQ_268B9C9DA76ED395 (user_id), INDEX idx_agent_actif (actif), UNIQUE INDEX uniq_agent_matricule (matricule), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE pointage (id INT AUTO_INCREMENT NOT NULL, agent_id INT NOT NULL, saisi_par_id INT DEFAULT NULL, jour DATE NOT NULL COMMENT '(DC2Type:date_immutable)', statut VARCHAR(1) NOT NULL, heure_arrivee DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', heure_depart DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', source VARCHAR(10) NOT NULL, commentaire VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', updated_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_7591B203414710B (agent_id), INDEX IDX_7591B20B0F809FE (saisi_par_id), INDEX idx_pointage_jour (jour), UNIQUE INDEX uniq_pointage_agent_jour (agent_id, jour), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE jour_calendrier (id INT AUTO_INCREMENT NOT NULL, cree_par_id INT DEFAULT NULL, jour DATE NOT NULL COMMENT '(DC2Type:date_immutable)', ouvrable TINYINT(1) NOT NULL, libelle VARCHAR(150) NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_FDB8AD1CFC29C013 (cree_par_id), UNIQUE INDEX uniq_jour_calendrier_jour (jour), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE agent ADD CONSTRAINT FK_268B9C9DED5CA9E6 FOREIGN KEY (service_id) REFERENCES service (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE agent ADD CONSTRAINT FK_268B9C9DA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE pointage ADD CONSTRAINT FK_7591B203414710B FOREIGN KEY (agent_id) REFERENCES agent (id)');
        $this->addSql('ALTER TABLE pointage ADD CONSTRAINT FK_7591B20B0F809FE FOREIGN KEY (saisi_par_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE jour_calendrier ADD CONSTRAINT FK_FDB8AD1CFC29C013 FOREIGN KEY (cree_par_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pointage DROP FOREIGN KEY FK_7591B203414710B');
        $this->addSql('ALTER TABLE pointage DROP FOREIGN KEY FK_7591B20B0F809FE');
        $this->addSql('ALTER TABLE agent DROP FOREIGN KEY FK_268B9C9DED5CA9E6');
        $this->addSql('ALTER TABLE agent DROP FOREIGN KEY FK_268B9C9DA76ED395');
        $this->addSql('ALTER TABLE jour_calendrier DROP FOREIGN KEY FK_FDB8AD1CFC29C013');
        $this->addSql('DROP TABLE pointage');
        $this->addSql('DROP TABLE agent');
        $this->addSql('DROP TABLE jour_calendrier');
    }
}
