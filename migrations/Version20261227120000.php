<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the server suspension date, so automatic deletion can count days from it';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server ADD suspended_at DATETIME DEFAULT NULL');

        // The real suspension date is unknown. Starting now can only postpone a deletion, never speed it up.
        $this->addSql(
            'UPDATE server SET suspended_at = :now WHERE is_suspended = 1 AND deleted_at IS NULL',
            ['now' => date('Y-m-d H:i:s')]
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE server DROP suspended_at');
    }
}
