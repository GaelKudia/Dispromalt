<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Devis : table suivi_devis (qui a validé chaque étape, et quand)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE suivi_devis (id INT AUTO_INCREMENT NOT NULL, devis_id INT NOT NULL, par_id INT DEFAULT NULL, statut VARCHAR(50) NOT NULL, par_identifiant VARCHAR(180) DEFAULT NULL, motif VARCHAR(500) DEFAULT NULL, le DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_282BE50841DEFADA (devis_id), INDEX IDX_282BE508468486AA (par_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql('ALTER TABLE suivi_devis ADD CONSTRAINT FK_282BE50841DEFADA FOREIGN KEY (devis_id) REFERENCES devis (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE suivi_devis ADD CONSTRAINT FK_282BE508468486AA FOREIGN KEY (par_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE suivi_devis');
    }
}
