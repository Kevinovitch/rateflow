<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RFL-30 : paires de devises favorites (mapping src/Infrastructure/Persistence/Doctrine/FavoriteMapping/FavoritePair.orm.xml).
 *
 * Généré par doctrine:migrations:diff.
 */
final class Version20261202181937 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Table favorite_pairs, paire (user_id, source_currency, target_currency) unique';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE favorite_pairs (user_id UUID NOT NULL, source_currency CHAR(3) NOT NULL, target_currency CHAR(3) NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        // Nommé : DoctrineFavoritePairRepository traduit sa violation en FavoritePairAlreadyAdded (409),
        // même entre deux requêtes simultanées
        $this->addSql('CREATE UNIQUE INDEX favorite_pairs_user_source_target_unique ON favorite_pairs (user_id, source_currency, target_currency)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE favorite_pairs');
    }
}
