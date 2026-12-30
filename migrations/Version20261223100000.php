<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fiches BAT : lien de validation envoyé au client (WhatsApp, e-mail)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE bat_visuel ADD lien_jeton VARCHAR(43) DEFAULT NULL, ADD lien_expire DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)'");
        $this->addSql('CREATE UNIQUE INDEX UNIQ_BE60C350A2260B54 ON bat_visuel (lien_jeton)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_BE60C350A2260B54 ON bat_visuel');
        $this->addSql('ALTER TABLE bat_visuel DROP lien_jeton, DROP lien_expire');
    }
}
