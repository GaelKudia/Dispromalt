<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Inventaire physique (stock initial d'ouverture + inventaires périodiques).
 * Ajoute uniquement les tables inventaire et ligne_inventaire : aucune table existante n'est modifiée.
 */
final class Version20261208120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Inventaire physique : tables inventaire et ligne_inventaire';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE inventaire (id INT AUTO_INCREMENT NOT NULL, cree_par_id INT DEFAULT NULL, valide_par_id INT DEFAULT NULL, numero VARCHAR(30) NOT NULL, type VARCHAR(20) NOT NULL, statut VARCHAR(20) NOT NULL, date_inventaire DATE NOT NULL, comptage_aveugle TINYINT(1) DEFAULT 1 NOT NULL, commentaire LONGTEXT DEFAULT NULL, created_at DATETIME NOT NULL, date_validation DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_338920E0F55AE19E (numero), INDEX IDX_338920E0FC29C013 (cree_par_id), INDEX IDX_338920E06AF12ED9 (valide_par_id), INDEX idx_inventaire_statut (statut), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE ligne_inventaire (id INT AUTO_INCREMENT NOT NULL, inventaire_id INT NOT NULL, attribut_id INT NOT NULL, compte_par_id INT DEFAULT NULL, position INT NOT NULL, designation VARCHAR(255) NOT NULL, variante VARCHAR(255) NOT NULL, categorie VARCHAR(255) DEFAULT NULL, quantite_systeme INT NOT NULL, quantite_comptee INT DEFAULT NULL, observation VARCHAR(255) DEFAULT NULL, date_comptage DATETIME DEFAULT NULL, INDEX IDX_D025CEFDCE430A85 (inventaire_id), INDEX IDX_D025CEFD51383AF3 (attribut_id), INDEX IDX_D025CEFD9C1DDF9D (compte_par_id), UNIQUE INDEX uniq_ligne_inventaire_attribut (inventaire_id, attribut_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE inventaire ADD CONSTRAINT FK_338920E0FC29C013 FOREIGN KEY (cree_par_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE inventaire ADD CONSTRAINT FK_338920E06AF12ED9 FOREIGN KEY (valide_par_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE ligne_inventaire ADD CONSTRAINT FK_D025CEFDCE430A85 FOREIGN KEY (inventaire_id) REFERENCES inventaire (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE ligne_inventaire ADD CONSTRAINT FK_D025CEFD51383AF3 FOREIGN KEY (attribut_id) REFERENCES article_attribut (id)');
        $this->addSql('ALTER TABLE ligne_inventaire ADD CONSTRAINT FK_D025CEFD9C1DDF9D FOREIGN KEY (compte_par_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE inventaire DROP FOREIGN KEY FK_338920E0FC29C013');
        $this->addSql('ALTER TABLE inventaire DROP FOREIGN KEY FK_338920E06AF12ED9');
        $this->addSql('ALTER TABLE ligne_inventaire DROP FOREIGN KEY FK_D025CEFDCE430A85');
        $this->addSql('ALTER TABLE ligne_inventaire DROP FOREIGN KEY FK_D025CEFD51383AF3');
        $this->addSql('ALTER TABLE ligne_inventaire DROP FOREIGN KEY FK_D025CEFD9C1DDF9D');
        $this->addSql('DROP TABLE ligne_inventaire');
        $this->addSql('DROP TABLE inventaire');
    }
}
