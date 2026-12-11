<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create centralized user notifications';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("
            CREATE TABLE notification (
                id INT AUTO_INCREMENT NOT NULL,
                user_id INT NOT NULL,
                title VARCHAR(180) NOT NULL,
                message LONGTEXT NOT NULL,
                type VARCHAR(50) NOT NULL,
                url VARCHAR(500) DEFAULT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                read_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX IDX_BF5476CAA76ED395 (user_id),
                INDEX idx_notification_user_created (user_id, created_at),
                INDEX idx_notification_user_read (user_id, read_at),
                PRIMARY KEY(id),
                CONSTRAINT FK_BF5476CAA76ED395
                    FOREIGN KEY (user_id) REFERENCES user (id)
                    ON DELETE CASCADE
            ) DEFAULT CHARACTER SET utf8mb4
              COLLATE utf8mb4_unicode_ci
              ENGINE = InnoDB
        ");
    }

    public function down(Schema $schema): void
    {
        // Suppression de la table uniquement en cas de rollback explicite.
        $this->addSql('DROP TABLE notification');
    }
}
