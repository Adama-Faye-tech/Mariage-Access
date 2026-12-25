<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225144500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute last_login_at et last_seen_at sur utilisateur pour afficher les agents connectés en temps réel';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE utilisateur
                ADD last_login_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                ADD last_seen_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)',
                ADD INDEX idx_utilisateur_last_seen (last_seen_at)
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE utilisateur
                DROP INDEX idx_utilisateur_last_seen,
                DROP COLUMN last_login_at,
                DROP COLUMN last_seen_at
        SQL);
    }
}
