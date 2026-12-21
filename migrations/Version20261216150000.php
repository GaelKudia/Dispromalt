<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gestion des présences : validation des périodes de paie par le coordonnateur.
 */
final class Version20261216150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Gestion des présences : table validation_periode';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE validation_periode (id INT AUTO_INCREMENT NOT NULL, soumise_par_id INT DEFAULT NULL, decision_par_id INT DEFAULT NULL, mois SMALLINT NOT NULL, annee SMALLINT NOT NULL, statut VARCHAR(10) NOT NULL, soumise_le DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', decision_le DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', motif VARCHAR(500) DEFAULT NULL, INDEX IDX_824670FD17930DCB (soumise_par_id), INDEX IDX_824670FD3F7F7BC9 (decision_par_id), UNIQUE INDEX uniq_validation_periode (annee, mois), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE validation_periode ADD CONSTRAINT FK_824670FD17930DCB FOREIGN KEY (soumise_par_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE validation_periode ADD CONSTRAINT FK_824670FD3F7F7BC9 FOREIGN KEY (decision_par_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE validation_periode DROP FOREIGN KEY FK_824670FD17930DCB');
        $this->addSql('ALTER TABLE validation_periode DROP FOREIGN KEY FK_824670FD3F7F7BC9');
        $this->addSql('DROP TABLE validation_periode');
    }
}
