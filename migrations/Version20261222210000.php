<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Schéma initial Mariage Access : utilisateur, invitation, historique_scan (MySQL utf8mb4)';
    }

    public function isTransactional(): bool
    {
        // MySQL effectue un commit implicite sur les instructions DDL.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE utilisateur (
                id INT AUTO_INCREMENT NOT NULL,
                nom VARCHAR(120) NOT NULL,
                email VARCHAR(180) NOT NULL,
                password VARCHAR(255) NOT NULL,
                roles JSON NOT NULL,
                is_active TINYINT(1) DEFAULT 1 NOT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                UNIQUE INDEX uniq_utilisateur_email (email),
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE invitation (
                id INT AUTO_INCREMENT NOT NULL,
                created_by_id INT DEFAULT NULL,
                code_public VARCHAR(20) NOT NULL,
                nom_invite VARCHAR(150) NOT NULL,
                telephone VARCHAR(30) DEFAULT NULL,
                table_label VARCHAR(60) DEFAULT NULL,
                note VARCHAR(500) DEFAULT NULL,
                token_hash CHAR(64) NOT NULL,
                qr_filename VARCHAR(120) DEFAULT NULL,
                qr_mime_type VARCHAR(40) DEFAULT NULL,
                statut VARCHAR(20) DEFAULT 'NON_UTILISEE' NOT NULL,
                created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                updated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                used_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                UNIQUE INDEX uniq_invitation_token_hash (token_hash),
                UNIQUE INDEX uniq_invitation_code_public (code_public),
                INDEX idx_invitation_nom (nom_invite),
                INDEX idx_invitation_telephone (telephone),
                INDEX idx_invitation_statut (statut),
                INDEX IDX_F11D61A2B03A8386 (created_by_id),
                PRIMARY KEY(id),
                CONSTRAINT FK_INVITATION_CREATED_BY FOREIGN KEY (created_by_id) REFERENCES utilisateur (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);

        $this->addSql(<<<'SQL'
            CREATE TABLE historique_scan (
                id INT AUTO_INCREMENT NOT NULL,
                invitation_id INT DEFAULT NULL,
                agent_id INT DEFAULT NULL,
                token_hash_tente CHAR(64) DEFAULT NULL,
                resultat VARCHAR(20) NOT NULL,
                message VARCHAR(255) NOT NULL,
                ip_address VARCHAR(45) DEFAULT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                scanned_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)',
                INDEX idx_historique_scanned_at (scanned_at),
                INDEX idx_historique_resultat (resultat),
                INDEX IDX_HISTORIQUE_INVITATION (invitation_id),
                INDEX IDX_HISTORIQUE_AGENT (agent_id),
                PRIMARY KEY(id),
                CONSTRAINT FK_HISTORIQUE_INVITATION FOREIGN KEY (invitation_id) REFERENCES invitation (id) ON DELETE SET NULL,
                CONSTRAINT FK_HISTORIQUE_AGENT FOREIGN KEY (agent_id) REFERENCES utilisateur (id) ON DELETE SET NULL
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE historique_scan');
        $this->addSql('DROP TABLE invitation');
        $this->addSql('DROP TABLE utilisateur');
    }
}
