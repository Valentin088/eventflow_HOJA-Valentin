<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204104346 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE processed_stripe_event (event_id VARCHAR(255) NOT NULL, type VARCHAR(100) NOT NULL, processed_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (event_id))');
        $this->addSql('ALTER TABLE event ADD price INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE registration ADD stripe_session_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER INDEX uniq_registration_user_event RENAME TO unique_user_event');
        $this->addSql('ALTER INDEX idx_registration_user RENAME TO IDX_62A8A7A7A76ED395');
        $this->addSql('ALTER INDEX idx_registration_event RENAME TO IDX_62A8A7A771F7E88B');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('DROP TABLE processed_stripe_event');
        $this->addSql('ALTER TABLE event DROP price');
        $this->addSql('ALTER TABLE registration DROP stripe_session_id');
        $this->addSql('ALTER INDEX unique_user_event RENAME TO uniq_registration_user_event');
        $this->addSql('ALTER INDEX idx_62a8a7a771f7e88b RENAME TO idx_registration_event');
        $this->addSql('ALTER INDEX idx_62a8a7a7a76ed395 RENAME TO idx_registration_user');
    }
}
