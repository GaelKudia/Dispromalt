<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bons de sortie : chef de service désigné (seul habilité à valider ou rejeter le bon)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bon_sortie ADD chef_designe_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE bon_sortie ADD CONSTRAINT FK_2843ABC850E3265C FOREIGN KEY (chef_designe_id) REFERENCES user (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_2843ABC850E3265C ON bon_sortie (chef_designe_id)');

        // Bons déjà en attente : le chef désigné n'était noté que dans le motif (« Délégué à : email »).
        $this->addSql("UPDATE bon_sortie b JOIN user u ON b.raison LIKE CONCAT('%Délégué à : ', u.email, '%')
            SET b.chef_designe_id = u.id
            WHERE b.statut = 'ATTENTE_CHEF_SERVICE' AND b.chef_designe_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE bon_sortie DROP FOREIGN KEY FK_2843ABC850E3265C');
        $this->addSql('DROP INDEX IDX_2843ABC850E3265C ON bon_sortie');
        $this->addSql('ALTER TABLE bon_sortie DROP chef_designe_id');
    }
}
