<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Permite asignar un examen semanal a un solo alumno.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE examen_semanal ADD alumno_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE examen_semanal ADD CONSTRAINT FK_examen_semanal_alumno FOREIGN KEY (alumno_id) REFERENCES `user` (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_examen_semanal_alumno ON examen_semanal (alumno_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE examen_semanal DROP FOREIGN KEY FK_examen_semanal_alumno');
        $this->addSql('DROP INDEX IDX_examen_semanal_alumno ON examen_semanal');
        $this->addSql('ALTER TABLE examen_semanal DROP alumno_id');
    }
}
