<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Guest list export: when a stay went into an exported list (NULL for every stay not exported
 * yet), and the column headings that replace the defaults (NULL for none).
 */
final class Version20270101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add guest_check_in.exported_at and guest_check_in_config.guest_list_headings (guest list export)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE guest_check_in ADD exported_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE guest_check_in_config ADD guest_list_headings JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE guest_check_in DROP exported_at');
        $this->addSql('ALTER TABLE guest_check_in_config DROP guest_list_headings');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
