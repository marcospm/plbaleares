<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Permite asignar un recurso específico a todos los alumnos, incluidos los que se den de alta después.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recurso_especifico ADD para_todos TINYINT(1) DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recurso_especifico DROP para_todos');
    }
}
