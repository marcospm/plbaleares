<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Crea la tabla de exámenes gratuitos descargables desde la página pública.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE examen_gratuito (id INT AUTO_INCREMENT NOT NULL, nombre VARCHAR(255) NOT NULL, nombre_archivo VARCHAR(255) NOT NULL, activo TINYINT(1) DEFAULT 1 NOT NULL, fecha_subida DATETIME NOT NULL, INDEX idx_examen_gratuito_activo (activo), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE examen_gratuito');
    }
}
