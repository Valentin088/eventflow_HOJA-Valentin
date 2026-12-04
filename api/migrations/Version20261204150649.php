<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204150649 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE registration ADD ticket_code VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE registration ADD ticket_sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_62A8A7A745CE25A0 ON registration (ticket_code)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP INDEX UNIQ_62A8A7A745CE25A0');
        $this->addSql('ALTER TABLE registration DROP ticket_code');
        $this->addSql('ALTER TABLE registration DROP ticket_sent_at');
    }
}
