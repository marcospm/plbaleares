<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Permite al alumno marcar archivos de psicotécnicos como realizados.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE realizacion_archivo_psicotecnico (id INT AUTO_INCREMENT NOT NULL, archivo_id INT NOT NULL, usuario_id INT NOT NULL, fecha DATETIME NOT NULL, INDEX IDX_REALIZACION_PSICO_ARCHIVO (archivo_id), UNIQUE INDEX uniq_realizacion_psico_usuario_archivo (usuario_id, archivo_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE realizacion_archivo_psicotecnico ADD CONSTRAINT FK_REALIZACION_PSICO_ARCHIVO FOREIGN KEY (archivo_id) REFERENCES archivo_psicotecnico (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE realizacion_archivo_psicotecnico ADD CONSTRAINT FK_REALIZACION_PSICO_USUARIO FOREIGN KEY (usuario_id) REFERENCES `user` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE realizacion_archivo_psicotecnico DROP FOREIGN KEY FK_REALIZACION_PSICO_ARCHIVO');
        $this->addSql('ALTER TABLE realizacion_archivo_psicotecnico DROP FOREIGN KEY FK_REALIZACION_PSICO_USUARIO');
        $this->addSql('DROP TABLE realizacion_archivo_psicotecnico');
    }
}
