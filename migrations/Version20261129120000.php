<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Cálculo configurable de las notas y reportes de error de los ejercicios psicotécnicos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE configuracion_nota (id INT AUTO_INCREMENT NOT NULL, fallos_examen INT NOT NULL, fallos_psicotecnico INT NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('INSERT INTO configuracion_nota (fallos_examen, fallos_psicotecnico) VALUES (4, 3)');
        $this->addSql('CREATE TABLE mensaje_ejercicio_psicotecnico (id INT AUTO_INCREMENT NOT NULL, mensaje LONGTEXT NOT NULL, fecha_creacion DATETIME NOT NULL, ejercicio_id INT NOT NULL, autor_id INT NOT NULL, INDEX IDX_MENSAJE_PSICO_EJERCICIO (ejercicio_id), INDEX IDX_MENSAJE_PSICO_AUTOR (autor_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico ADD CONSTRAINT FK_MENSAJE_PSICO_EJERCICIO FOREIGN KEY (ejercicio_id) REFERENCES ejercicio_psicotecnico (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico ADD CONSTRAINT FK_MENSAJE_PSICO_AUTOR FOREIGN KEY (autor_id) REFERENCES `user` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico DROP FOREIGN KEY FK_MENSAJE_PSICO_EJERCICIO');
        $this->addSql('ALTER TABLE mensaje_ejercicio_psicotecnico DROP FOREIGN KEY FK_MENSAJE_PSICO_AUTOR');
        $this->addSql('DROP TABLE mensaje_ejercicio_psicotecnico');
        $this->addSql('DROP TABLE configuracion_nota');
    }
}
