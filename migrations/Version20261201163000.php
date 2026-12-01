<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201163000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Añade el tipo y el contador de descargas de los exámenes gratuitos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE examen_gratuito ADD tipo VARCHAR(20) DEFAULT 'temario' NOT NULL, ADD descargas INT DEFAULT 0 NOT NULL, ADD ultima_descarga DATETIME DEFAULT NULL");
        $this->addSql("UPDATE examen_gratuito SET tipo = 'ordenanzas' WHERE LOWER(nombre) LIKE '%oomm%' OR LOWER(nombre) LIKE '%ordenanza%'");
        $this->addSql("UPDATE examen_gratuito SET tipo = 'psicotecnico' WHERE LOWER(nombre) LIKE '%psico%'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE examen_gratuito DROP tipo, DROP descargas, DROP ultima_descarga');
    }
}
