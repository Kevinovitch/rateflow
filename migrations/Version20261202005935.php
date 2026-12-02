<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RFL-15 : historique des conversions (mapping src/Infrastructure/Persistence/Doctrine/ConversionMapping/Conversion.orm.xml,
 * docs/adr/0015-historique-des-conversions-sur-evenement.md).
 *
 * Généré par doctrine:migrations:diff ; seul l'ordre décroissant de l'index est ajouté à la main.
 */
final class Version20261202005935 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Table conversions, montants et taux en NUMERIC, index (user_id, performed_at DESC)';
    }

    public function up(Schema $schema): void
    {
        // Montants NUMERIC(19, 4) et taux NUMERIC(24, 12) (ADR 0010) : jamais de float ni de double precision
        $this->addSql('CREATE TABLE conversions (user_id UUID NOT NULL, source_amount NUMERIC(19, 4) NOT NULL, source_currency CHAR(3) NOT NULL, converted_amount NUMERIC(19, 4) NOT NULL, converted_currency CHAR(3) NOT NULL, rate NUMERIC(24, 12) NOT NULL, rate_date DATE NOT NULL, performed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        // Historique d'un utilisateur, du plus récent au plus ancien (lecture paginée, RFL-16). DBAL ne décrit
        // pas le sens d'un index : DESC est ajouté ici, sans écart de schéma pour doctrine:schema:validate
        $this->addSql('CREATE INDEX conversions_user_id_performed_at_idx ON conversions (user_id, performed_at DESC)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE conversions');
    }
}
