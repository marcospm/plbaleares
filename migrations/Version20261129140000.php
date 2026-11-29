<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Enlaza las notificaciones de error psicotécnico con el ejercicio reportado.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notificacion ADD ejercicio_psicotecnico_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE notificacion ADD CONSTRAINT FK_NOTIFICACION_EJERCICIO_PSICO FOREIGN KEY (ejercicio_psicotecnico_id) REFERENCES ejercicio_psicotecnico (id) ON DELETE SET NULL');
        $this->addSql('CREATE INDEX IDX_NOTIFICACION_EJERCICIO_PSICO ON notificacion (ejercicio_psicotecnico_id)');
        $this->addSql("UPDATE notificacion n INNER JOIN ejercicio_psicotecnico e ON n.mensaje LIKE CONCAT('%ejercicio psicotécnico #', e.id, '. Mensaje:%') SET n.ejercicio_psicotecnico_id = e.id WHERE n.tipo = 'error_psicotecnico' AND n.ejercicio_psicotecnico_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE notificacion DROP FOREIGN KEY FK_NOTIFICACION_EJERCICIO_PSICO');
        $this->addSql('DROP INDEX IDX_NOTIFICACION_EJERCICIO_PSICO ON notificacion');
        $this->addSql('ALTER TABLE notificacion DROP ejercicio_psicotecnico_id');
    }
}
