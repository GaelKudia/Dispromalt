<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261221150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fiches de suivi BAT : fiche, versions (visuels, couleurs dominantes, accord du client), suivi, rôle des services dans le circuit';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE bat_visuel (id INT AUTO_INCREMENT NOT NULL, bat_id INT NOT NULL, version INT NOT NULL, depose_par VARCHAR(180) DEFAULT NULL, depose_le DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', accord_mode VARCHAR(20) DEFAULT NULL, accord_nom VARCHAR(180) DEFAULT NULL, accord_le DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', accord_fichier VARCHAR(80) DEFAULT NULL, accord_recueilli_par VARCHAR(180) DEFAULT NULL, INDEX IDX_BE60C3502DF17AE6 (bat_id), UNIQUE INDEX uniq_bat_visuel_version (bat_id, version), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bat_image (id INT AUTO_INCREMENT NOT NULL, visuel_id INT NOT NULL, ordre INT NOT NULL, fichier VARCHAR(80) NOT NULL, support VARCHAR(60) DEFAULT NULL, taille VARCHAR(60) DEFAULT NULL, emplacement VARCHAR(180) DEFAULT NULL, quantite INT DEFAULT NULL, INDEX IDX_6E3DA0F19559EF01 (visuel_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bat_couleur (id INT AUTO_INCREMENT NOT NULL, visuel_id INT NOT NULL, ordre INT NOT NULL, hex VARCHAR(7) NOT NULL, pantone VARCHAR(60) DEFAULT NULL, cyan SMALLINT NOT NULL, magenta SMALLINT NOT NULL, jaune SMALLINT NOT NULL, noir SMALLINT NOT NULL, INDEX IDX_DD32DA739559EF01 (visuel_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE suivi_bat (id INT AUTO_INCREMENT NOT NULL, bat_id INT NOT NULL, action VARCHAR(180) NOT NULL, statut VARCHAR(30) NOT NULL, par VARCHAR(180) DEFAULT NULL, motif VARCHAR(500) DEFAULT NULL, le DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', INDEX IDX_6F5369E52DF17AE6 (bat_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE bat (id INT AUTO_INCREMENT NOT NULL, commercial_id INT DEFAULT NULL, infographe_id INT DEFAULT NULL, annee SMALLINT NOT NULL, sequence INT NOT NULL, statut VARCHAR(30) NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', commercial_nom VARCHAR(180) NOT NULL, client VARCHAR(180) NOT NULL, contact_client VARCHAR(180) NOT NULL, numero_facture VARCHAR(60) NOT NULL, bon_commande VARCHAR(60) DEFAULT NULL, campagne VARCHAR(180) DEFAULT NULL, taille VARCHAR(100) NOT NULL, quantite INT NOT NULL, date_livraison DATE NOT NULL COMMENT '(DC2Type:date_immutable)', media VARCHAR(20) NOT NULL, media_autre VARCHAR(100) DEFAULT NULL, finissage VARCHAR(20) NOT NULL, soudure TINYINT(1) NOT NULL, instructions VARCHAR(1000) DEFAULT NULL, infographe_nom VARCHAR(180) DEFAULT NULL, infographie_debut DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', infographie_fin DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', travail VARCHAR(20) DEFAULT NULL, motif_rejet VARCHAR(500) DEFAULT NULL, INDEX IDX_9F9C299F7854071C (commercial_id), INDEX IDX_9F9C299F13D23D2B (infographe_id), INDEX idx_bat_statut (statut), UNIQUE INDEX uniq_bat_numero (annee, sequence), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bat_visuel ADD CONSTRAINT FK_BE60C3502DF17AE6 FOREIGN KEY (bat_id) REFERENCES bat (id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bat_image ADD CONSTRAINT FK_6E3DA0F19559EF01 FOREIGN KEY (visuel_id) REFERENCES bat_visuel (id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bat_couleur ADD CONSTRAINT FK_DD32DA739559EF01 FOREIGN KEY (visuel_id) REFERENCES bat_visuel (id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE suivi_bat ADD CONSTRAINT FK_6F5369E52DF17AE6 FOREIGN KEY (bat_id) REFERENCES bat (id) ON DELETE CASCADE
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bat ADD CONSTRAINT FK_9F9C299F7854071C FOREIGN KEY (commercial_id) REFERENCES user (id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE bat ADD CONSTRAINT FK_9F9C299F13D23D2B FOREIGN KEY (infographe_id) REFERENCES user (id) ON DELETE SET NULL
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE service ADD fonction_bat VARCHAR(20) DEFAULT NULL
            SQL);

        // Rattachement d'après le nom ; l'administrateur corrige dans « Services du circuit BAT ».
        $this->addSql("UPDATE service SET fonction_bat = CASE
            WHEN LOWER(nom) LIKE '%infograph%' THEN 'INFOGRAPHIE'
            WHEN LOWER(nom) LIKE '%num%rique%' OR LOWER(nom) LIKE '%digital%' THEN 'IMPRESSION'
            WHEN LOWER(nom) LIKE 'd%co%pub%' THEN 'DECO_PUB'
            WHEN LOWER(nom) LIKE '%commercial%' THEN 'COMMERCIAL'
            ELSE NULL END");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE bat_image');
        $this->addSql('DROP TABLE bat_couleur');
        $this->addSql('DROP TABLE suivi_bat');
        $this->addSql('DROP TABLE bat_visuel');
        $this->addSql('DROP TABLE bat');
        $this->addSql('ALTER TABLE service DROP fonction_bat');
    }
}
