<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204153000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the missing foreign keys to stock movements';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE mouvement_stock
             ADD CONSTRAINT FK_61E2C8EB7294869C
             FOREIGN KEY (article_id) REFERENCES article (id)
             ON DELETE CASCADE'
        );

        $this->addSql(
            'ALTER TABLE mouvement_stock
             ADD CONSTRAINT FK_61E2C8EB51383AF3
             FOREIGN KEY (attribut_id) REFERENCES article_attribut (id)
             ON DELETE SET NULL'
        );

        $this->addSql(
            'ALTER TABLE mouvement_stock
             ADD CONSTRAINT FK_61E2C8EBFAE26142
             FOREIGN KEY (effectue_par_id) REFERENCES user (id)
             ON DELETE SET NULL'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql(
            'ALTER TABLE mouvement_stock
             DROP FOREIGN KEY FK_61E2C8EBFAE26142'
        );

        $this->addSql(
            'ALTER TABLE mouvement_stock
             DROP FOREIGN KEY FK_61E2C8EB51383AF3'
        );

        $this->addSql(
            'ALTER TABLE mouvement_stock
             DROP FOREIGN KEY FK_61E2C8EB7294869C'
        );
    }
}