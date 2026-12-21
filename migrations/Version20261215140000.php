<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Gestion des présences : téléphones des agents (appareil_pointage) et codes d'activation.
 * Aucune table existante n'est modifiée.
 */
final class Version20261215140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Gestion des présences : tables appareil_pointage et code_activation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE appareil_pointage (id INT AUTO_INCREMENT NOT NULL, agent_id INT NOT NULL, active_par_id INT DEFAULT NULL, revoque_par_id INT DEFAULT NULL, empreinte_jeton VARCHAR(64) NOT NULL, navigateur VARCHAR(255) DEFAULT NULL, active_le DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', revoque_le DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', dernier_usage DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_B0CFBE603414710B (agent_id), INDEX IDX_B0CFBE60D9BD5FBD (active_par_id), INDEX IDX_B0CFBE60D852593C (revoque_par_id), UNIQUE INDEX uniq_appareil_jeton (empreinte_jeton), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE code_activation (id INT AUTO_INCREMENT NOT NULL, agent_id INT NOT NULL, cree_par_id INT DEFAULT NULL, empreinte_code VARCHAR(64) NOT NULL, cree_le DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', expire_le DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', utilise_le DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', annule TINYINT(1) DEFAULT 0 NOT NULL, INDEX IDX_34C69D913414710B (agent_id), INDEX IDX_34C69D91FC29C013 (cree_par_id), UNIQUE INDEX uniq_code_activation_empreinte (empreinte_code), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE appareil_pointage ADD CONSTRAINT FK_B0CFBE603414710B FOREIGN KEY (agent_id) REFERENCES agent (id)');
        $this->addSql('ALTER TABLE appareil_pointage ADD CONSTRAINT FK_B0CFBE60D9BD5FBD FOREIGN KEY (active_par_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE appareil_pointage ADD CONSTRAINT FK_B0CFBE60D852593C FOREIGN KEY (revoque_par_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE code_activation ADD CONSTRAINT FK_34C69D913414710B FOREIGN KEY (agent_id) REFERENCES agent (id)');
        $this->addSql('ALTER TABLE code_activation ADD CONSTRAINT FK_34C69D91FC29C013 FOREIGN KEY (cree_par_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE appareil_pointage DROP FOREIGN KEY FK_B0CFBE603414710B');
        $this->addSql('ALTER TABLE appareil_pointage DROP FOREIGN KEY FK_B0CFBE60D9BD5FBD');
        $this->addSql('ALTER TABLE appareil_pointage DROP FOREIGN KEY FK_B0CFBE60D852593C');
        $this->addSql('ALTER TABLE code_activation DROP FOREIGN KEY FK_34C69D913414710B');
        $this->addSql('ALTER TABLE code_activation DROP FOREIGN KEY FK_34C69D91FC29C013');
        $this->addSql('DROP TABLE appareil_pointage');
        $this->addSql('DROP TABLE code_activation');
    }
}
