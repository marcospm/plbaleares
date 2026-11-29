<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Banco de ejercicios psicotécnicos por tipo y dificultad, y los tests hechos por los alumnos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE dificultad_psicotecnico (id INT AUTO_INCREMENT NOT NULL, nombre VARCHAR(80) NOT NULL, orden INT DEFAULT 0 NOT NULL, activo TINYINT DEFAULT 1 NOT NULL, UNIQUE INDEX uniq_dificultad_psico_nombre (nombre), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE ejercicio_psicotecnico (id INT AUTO_INCREMENT NOT NULL, tipo VARCHAR(32) NOT NULL, enunciado LONGTEXT NOT NULL, figura MEDIUMTEXT DEFAULT NULL, opcion_a LONGTEXT NOT NULL, opcion_b LONGTEXT NOT NULL, opcion_c LONGTEXT NOT NULL, opcion_d LONGTEXT NOT NULL, respuesta_correcta VARCHAR(1) NOT NULL, solucion LONGTEXT NOT NULL, activo TINYINT DEFAULT 1 NOT NULL, dificultad_id INT NOT NULL, INDEX idx_ejercicio_psico_busqueda (tipo, dificultad_id, activo), INDEX idx_ejercicio_psico_dificultad (dificultad_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE examen_psicotecnico (id INT AUTO_INCREMENT NOT NULL, dificultad_nombre VARCHAR(80) NOT NULL, tipos JSON NOT NULL, numero_preguntas INT NOT NULL, fecha DATETIME NOT NULL, nota NUMERIC(4, 2) NOT NULL, aciertos INT NOT NULL, errores INT NOT NULL, en_blanco INT DEFAULT 0 NOT NULL, respuestas JSON NOT NULL, preguntas_ids JSON NOT NULL, usuario_id INT NOT NULL, dificultad_id INT DEFAULT NULL, INDEX IDX_1E89B20FDB38439E (usuario_id), INDEX idx_examen_psico_usuario_fecha (usuario_id, fecha), INDEX idx_examen_psico_dificultad (dificultad_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE ejercicio_psicotecnico ADD CONSTRAINT FK_5701A2F435BBBA4A FOREIGN KEY (dificultad_id) REFERENCES dificultad_psicotecnico (id)');
        $this->addSql('ALTER TABLE examen_psicotecnico ADD CONSTRAINT FK_1E89B20FDB38439E FOREIGN KEY (usuario_id) REFERENCES `user` (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE examen_psicotecnico ADD CONSTRAINT FK_1E89B20F35BBBA4A FOREIGN KEY (dificultad_id) REFERENCES dificultad_psicotecnico (id) ON DELETE SET NULL');
        $this->addSql("INSERT INTO dificultad_psicotecnico (nombre, orden, activo) VALUES ('Estándar', 1, 1), ('Alta', 2, 1)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE examen_psicotecnico DROP FOREIGN KEY FK_1E89B20FDB38439E');
        $this->addSql('ALTER TABLE examen_psicotecnico DROP FOREIGN KEY FK_1E89B20F35BBBA4A');
        $this->addSql('ALTER TABLE ejercicio_psicotecnico DROP FOREIGN KEY FK_5701A2F435BBBA4A');
        $this->addSql('DROP TABLE examen_psicotecnico');
        $this->addSql('DROP TABLE ejercicio_psicotecnico');
        $this->addSql('DROP TABLE dificultad_psicotecnico');
    }
}
