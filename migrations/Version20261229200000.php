<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Guarda el PDF del horario mensual de la academia.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE horario_academia (id INT AUTO_INCREMENT NOT NULL, subido_por_id INT DEFAULT NULL, mes INT NOT NULL, anio INT NOT NULL, ruta_archivo VARCHAR(255) NOT NULL, nombre_archivo_original VARCHAR(255) DEFAULT NULL, fecha_subida DATETIME NOT NULL, UNIQUE INDEX uniq_horario_academia_mes_anio (mes, anio), INDEX IDX_HORARIO_ACADEMIA_SUBIDO_POR (subido_por_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE horario_academia ADD CONSTRAINT FK_HORARIO_ACADEMIA_SUBIDO_POR FOREIGN KEY (subido_por_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE horario_academia DROP FOREIGN KEY FK_HORARIO_ACADEMIA_SUBIDO_POR');
        $this->addSql('DROP TABLE horario_academia');
    }
}
