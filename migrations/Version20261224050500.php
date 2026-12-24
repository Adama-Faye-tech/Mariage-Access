<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224050500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contrôle anti-passback entrées, sorties et réentrées (ajout colonnes additives sans perte de données)';
    }

    public function isTransactional(): bool
    {
        // MySQL effectue un commit implicite sur les instructions DDL.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE invitation
                ADD etat_presence VARCHAR(20) DEFAULT 'ABSENT' NOT NULL,
                ADD last_entry_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                ADD last_exit_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                ADD INDEX idx_invitation_etat_presence (etat_presence)
        SQL);

        // Préserve l'état des invités déjà entrés lors des tests ou scans précédents :
        // ils sont considérés "PRESENT" (impossible de réentrer sans enregistrer d'abord une sortie).
        $this->addSql(<<<'SQL'
            UPDATE invitation
            SET etat_presence = 'PRESENT',
                last_entry_at = used_at
            WHERE statut = 'UTILISEE'
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE historique_scan
                ADD type_scan VARCHAR(20) DEFAULT 'ENTREE' NOT NULL,
                MODIFY resultat VARCHAR(30) NOT NULL,
                ADD INDEX idx_historique_type_scan (type_scan)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE historique_scan
                DROP INDEX idx_historique_type_scan,
                DROP COLUMN type_scan,
                MODIFY resultat VARCHAR(20) NOT NULL
        SQL);

        $this->addSql(<<<'SQL'
            ALTER TABLE invitation
                DROP INDEX idx_invitation_etat_presence,
                DROP COLUMN etat_presence,
                DROP COLUMN last_entry_at,
                DROP COLUMN last_exit_at
        SQL);
    }
}
