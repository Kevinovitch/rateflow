<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RFL-8 : table des utilisateurs (mapping src/Infrastructure/Persistence/Doctrine/Mapping/User.orm.xml).
 */
final class Version20261201150313 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Table users, adresse e-mail unique';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE users (id UUID NOT NULL, email VARCHAR(180) NOT NULL, password VARCHAR(255) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        // Nommé : DoctrineUserRepository traduit sa violation en EmailAlreadyUsed
        $this->addSql('CREATE UNIQUE INDEX users_email_unique ON users (email)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE users');
    }
}
