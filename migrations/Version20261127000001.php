<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create mouvement_stock table for stock journal';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS mouvement_stock (
            id INT AUTO_INCREMENT NOT NULL,
            article_id INT NOT NULL,
            attribut_id INT DEFAULT NULL,
            effectue_par_id INT DEFAULT NULL,
            type VARCHAR(20) NOT NULL,
            motif VARCHAR(30) NOT NULL,
            quantite INT NOT NULL,
            quantite_avant INT NOT NULL,
            quantite_apres INT NOT NULL,
            date_mouvement DATETIME NOT NULL,
            reference VARCHAR(255) DEFAULT NULL,
            commentaire LONGTEXT DEFAULT NULL,
            INDEX idx_mvt_stock_date (date_mouvement),
            INDEX idx_mvt_stock_type (type),
            INDEX idx_mvt_stock_article (article_id),
            INDEX idx_mvt_stock_attribut (attribut_id),
            INDEX idx_mvt_stock_user (effectue_par_id),
            PRIMARY KEY(id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS mouvement_stock');
    }
}
