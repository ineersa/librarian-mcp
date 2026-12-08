<?php

declare(strict_types=1);

namespace DoctrineMigrations\Postgres;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261208165950 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE index_generations ADD delta_round BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE index_generations ADD change_tracked BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE om_observations ADD memory_revision INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_om_observation_revision ON om_observations (memory_revision)');
        $this->addSql('ALTER TABLE om_reflections ADD memory_revision INT DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_om_reflection_revision ON om_reflections (memory_revision)');
        $this->addSql('ALTER TABLE projects ADD memory_deleted_revision INT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE index_generations DROP delta_round');
        $this->addSql('ALTER TABLE index_generations DROP change_tracked');
        $this->addSql('DROP INDEX idx_om_observation_revision');
        $this->addSql('ALTER TABLE om_observations DROP memory_revision');
        $this->addSql('DROP INDEX idx_om_reflection_revision');
        $this->addSql('ALTER TABLE om_reflections DROP memory_revision');
        $this->addSql('ALTER TABLE projects DROP memory_deleted_revision');
    }
}
