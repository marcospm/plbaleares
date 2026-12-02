<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202080000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Añade el ranking anónimo de notas de los exámenes gratuitos.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE participante_ranking (id INT AUTO_INCREMENT NOT NULL, alias VARCHAR(40) NOT NULL, token_hash VARCHAR(64) NOT NULL, creado_en DATETIME NOT NULL, UNIQUE INDEX uniq_participante_ranking_alias (alias), UNIQUE INDEX uniq_participante_ranking_token (token_hash), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE nota_examen_gratuito (id INT AUTO_INCREMENT NOT NULL, participante_id INT NOT NULL, examen_id INT NOT NULL, aciertos INT NOT NULL, errores INT NOT NULL, total_preguntas INT NOT NULL, nota NUMERIC(4, 2) NOT NULL, publicada_en DATETIME NOT NULL, actualizada_en DATETIME NOT NULL, INDEX idx_nota_examen_gratuito_examen (examen_id), UNIQUE INDEX uniq_nota_participante_examen (participante_id, examen_id), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE nota_examen_gratuito ADD CONSTRAINT FK_NOTA_EXAMEN_GRATUITO_PARTICIPANTE FOREIGN KEY (participante_id) REFERENCES participante_ranking (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE nota_examen_gratuito ADD CONSTRAINT FK_NOTA_EXAMEN_GRATUITO_EXAMEN FOREIGN KEY (examen_id) REFERENCES examen_gratuito (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE nota_examen_gratuito DROP FOREIGN KEY FK_NOTA_EXAMEN_GRATUITO_PARTICIPANTE');
        $this->addSql('ALTER TABLE nota_examen_gratuito DROP FOREIGN KEY FK_NOTA_EXAMEN_GRATUITO_EXAMEN');
        $this->addSql('DROP TABLE nota_examen_gratuito');
        $this->addSql('DROP TABLE participante_ranking');
    }
}
