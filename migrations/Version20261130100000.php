<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Añade la dificultad a los archivos de exámenes psicotécnicos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE archivo_psicotecnico ADD dificultad_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE archivo_psicotecnico ADD CONSTRAINT FK_ARCHIVO_PSICO_DIFICULTAD FOREIGN KEY (dificultad_id) REFERENCES dificultad_psicotecnico (id) ON DELETE RESTRICT');
        $this->addSql('CREATE INDEX IDX_ARCHIVO_PSICO_DIFICULTAD ON archivo_psicotecnico (dificultad_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE archivo_psicotecnico DROP FOREIGN KEY FK_ARCHIVO_PSICO_DIFICULTAD');
        $this->addSql('DROP INDEX IDX_ARCHIVO_PSICO_DIFICULTAD ON archivo_psicotecnico');
        $this->addSql('ALTER TABLE archivo_psicotecnico DROP dificultad_id');
    }
}
