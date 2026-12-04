<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261204133000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Guarda qué exámenes PDF ha marcado como realizados cada alumno.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE realizacion_examen_pdf (id INT AUTO_INCREMENT NOT NULL, examen_pdf_id INT NOT NULL, usuario_id INT NOT NULL, fecha DATETIME NOT NULL, INDEX IDX_realizacion_examen_pdf_examen (examen_pdf_id), INDEX IDX_realizacion_examen_pdf_usuario (usuario_id), UNIQUE INDEX uniq_realizacion_examen_pdf_usuario (usuario_id, examen_pdf_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE realizacion_examen_pdf ADD CONSTRAINT FK_realizacion_examen_pdf_examen FOREIGN KEY (examen_pdf_id) REFERENCES examen_pdf (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE realizacion_examen_pdf ADD CONSTRAINT FK_realizacion_examen_pdf_usuario FOREIGN KEY (usuario_id) REFERENCES `user` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE realizacion_examen_pdf DROP FOREIGN KEY FK_realizacion_examen_pdf_examen');
        $this->addSql('ALTER TABLE realizacion_examen_pdf DROP FOREIGN KEY FK_realizacion_examen_pdf_usuario');
        $this->addSql('DROP TABLE realizacion_examen_pdf');
    }
}
