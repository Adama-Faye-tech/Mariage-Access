<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225023000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute le champ dossier (nullable, indexé) sur invitation pour regrouper et exporter les cartes par dossier';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE invitation
                ADD dossier VARCHAR(100) DEFAULT NULL,
                ADD INDEX idx_invitation_dossier (dossier)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE invitation
                DROP INDEX idx_invitation_dossier,
                DROP COLUMN dossier
        SQL);
    }
}
