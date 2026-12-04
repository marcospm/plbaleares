<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Guarda qué exámenes semanales pasados ha marcado como realizados cada alumno.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE realizacion_examen_semanal (id INT AUTO_INCREMENT NOT NULL, examen_id INT NOT NULL, usuario_id INT NOT NULL, fecha DATETIME NOT NULL, INDEX IDX_realizacion_examen_semanal_examen (examen_id), INDEX IDX_realizacion_examen_semanal_usuario (usuario_id), UNIQUE INDEX uniq_realizacion_examen_semanal_usuario (usuario_id, examen_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE realizacion_examen_semanal ADD CONSTRAINT FK_realizacion_examen_semanal_examen FOREIGN KEY (examen_id) REFERENCES examen_semanal (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE realizacion_examen_semanal ADD CONSTRAINT FK_realizacion_examen_semanal_usuario FOREIGN KEY (usuario_id) REFERENCES `user` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE realizacion_examen_semanal DROP FOREIGN KEY FK_realizacion_examen_semanal_examen');
        $this->addSql('ALTER TABLE realizacion_examen_semanal DROP FOREIGN KEY FK_realizacion_examen_semanal_usuario');
        $this->addSql('DROP TABLE realizacion_examen_semanal');
    }
}
