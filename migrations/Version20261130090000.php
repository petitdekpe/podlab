<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Séances à la demande : type de diffusion, lancement (24 h de validité) et position de lecture par billet.
 */
final class Version20261130090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Séance à la demande : live_direct.a_la_demande, suivi du visionnage sur live_code';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('live_direct')->addColumn('a_la_demande', Types::BOOLEAN, ['default' => false]);

        $c = $schema->getTable('live_code');
        $c->addColumn('seance_lancee_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $c->addColumn('position', Types::INTEGER, ['default' => 0]);
        $c->addColumn('position_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
        $c->addColumn('seance_terminee_at', Types::DATETIME_IMMUTABLE, ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('live_direct')->dropColumn('a_la_demande');

        $c = $schema->getTable('live_code');
        $c->dropColumn('seance_lancee_at');
        $c->dropColumn('position');
        $c->dropColumn('position_at');
        $c->dropColumn('seance_terminee_at');
    }
}
