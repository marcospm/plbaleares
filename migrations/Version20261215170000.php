<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Permite responder a los reportes de error de los ejercicios psicotécnicos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico ADD es_respuesta TINYINT(1) DEFAULT 0 NOT NULL, ADD mensaje_padre_id INT DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_MENSAJE_PSICO_PADRE ON mensaje_ejercicio_psicotecnico (mensaje_padre_id)');
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico ADD CONSTRAINT FK_MENSAJE_PSICO_PADRE FOREIGN KEY (mensaje_padre_id) REFERENCES mensaje_ejercicio_psicotecnico (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico DROP FOREIGN KEY FK_MENSAJE_PSICO_PADRE');
        $this->addSql('DROP INDEX IDX_MENSAJE_PSICO_PADRE ON mensaje_ejercicio_psicotecnico');
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico DROP es_respuesta, DROP mensaje_padre_id');
    }
}
