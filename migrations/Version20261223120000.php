<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sous-services (Digital 1 et Digital 2 dans Numérique) et atelier d\'impression des fiches BAT';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service ADD parent_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE service ADD CONSTRAINT FK_E19D9AD2727ACA70 FOREIGN KEY (parent_id) REFERENCES service (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_E19D9AD2727ACA70 ON service (parent_id)');
        $this->addSql('ALTER TABLE bat ADD atelier_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE bat ADD CONSTRAINT FK_9F9C299F82E2CF35 FOREIGN KEY (atelier_id) REFERENCES service (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_9F9C299F82E2CF35 ON bat (atelier_id)');

        // Production : les services 3 et 5, nommés « numérique » comme le service 1, sont ses ateliers
        // Digital 1 et Digital 2. Rien ne change si ces services n'existent pas ou ont déjà été renommés.
        $this->addSql("UPDATE service s
            JOIN service p ON p.id = 1 AND p.nom = 'numérique'
            SET s.nom = CASE s.id WHEN 3 THEN 'Digital 1' ELSE 'Digital 2' END,
                s.parent_id = p.id,
                s.fonction_bat = 'IMPRESSION'
            WHERE s.id IN (3, 5) AND s.nom = 'numérique' AND s.parent_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("UPDATE service SET nom = 'numérique' WHERE id IN (3, 5) AND parent_id = 1 AND nom IN ('Digital 1', 'Digital 2')");
        $this->addSql('ALTER TABLE bat DROP FOREIGN KEY FK_9F9C299F82E2CF35');
        $this->addSql('DROP INDEX IDX_9F9C299F82E2CF35 ON bat');
        $this->addSql('ALTER TABLE bat DROP atelier_id');
        $this->addSql('ALTER TABLE service DROP FOREIGN KEY FK_E19D9AD2727ACA70');
        $this->addSql('DROP INDEX IDX_E19D9AD2727ACA70 ON service');
        $this->addSql('ALTER TABLE service DROP parent_id');
    }
}
