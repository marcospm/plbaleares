<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130180000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Reserva las preguntas de un examen semanal y permite un semanal de psicotécnicos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE pregunta ADD reservada_examen TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE pregunta_municipal ADD reservada_examen TINYINT(1) DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE examen_semanal ADD psicotecnico TINYINT(1) DEFAULT 0 NOT NULL, ADD ejercicios_ids JSON DEFAULT NULL, ADD dificultad_psicotecnico_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE examen_semanal ADD CONSTRAINT FK_EXAMEN_SEMANAL_DIFICULTAD_PSICO FOREIGN KEY (dificultad_psicotecnico_id) REFERENCES dificultad_psicotecnico (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_EXAMEN_SEMANAL_DIFICULTAD_PSICO ON examen_semanal (dificultad_psicotecnico_id)');
        $this->addSql('ALTER TABLE examen_psicotecnico ADD examen_semanal_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE examen_psicotecnico ADD CONSTRAINT FK_EXAMEN_PSICO_SEMANAL FOREIGN KEY (examen_semanal_id) REFERENCES examen_semanal (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_EXAMEN_PSICO_SEMANAL ON examen_psicotecnico (examen_semanal_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE examen_psicotecnico DROP FOREIGN KEY FK_EXAMEN_PSICO_SEMANAL');
        $this->addSql('DROP INDEX IDX_EXAMEN_PSICO_SEMANAL ON examen_psicotecnico');
        $this->addSql('ALTER TABLE examen_psicotecnico DROP examen_semanal_id');
        $this->addSql('ALTER TABLE examen_semanal DROP FOREIGN KEY FK_EXAMEN_SEMANAL_DIFICULTAD_PSICO');
        $this->addSql('DROP INDEX IDX_EXAMEN_SEMANAL_DIFICULTAD_PSICO ON examen_semanal');
        $this->addSql('ALTER TABLE examen_semanal DROP psicotecnico, DROP ejercicios_ids, DROP dificultad_psicotecnico_id');
        $this->addSql('ALTER TABLE pregunta DROP reservada_examen');
        $this->addSql('ALTER TABLE pregunta_municipal DROP reservada_examen');
    }
}
