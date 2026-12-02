<?php

namespace App\Entity;

enum TipoExamenGratuito: string
{
    case TEMARIO = 'temario';
    case ORDENANZAS = 'ordenanzas';
    case PSICOTECNICO = 'psicotecnico';

    public function etiqueta(): string
    {
        return match ($this) {
            self::TEMARIO => 'Temario general',
            self::ORDENANZAS => 'Ordenanzas',
            self::PSICOTECNICO => 'Psicotécnico',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::TEMARIO => '#0071B5',
            self::ORDENANZAS => '#0E8A6A',
            self::PSICOTECNICO => '#6D4AD4',
        };
    }

    public function fondo(): string
    {
        return match ($this) {
            self::TEMARIO => '#E7F3FB',
            self::ORDENANZAS => '#E6F6F1',
            self::PSICOTECNICO => '#F1ECFC',
        };
    }

    /** Cada cuántos fallos se resta el valor de un acierto. */
    public function fallosPorAcierto(): int
    {
        return match ($this) {
            self::TEMARIO, self::ORDENANZAS => 4,
            self::PSICOTECNICO => 3,
        };
    }

    public function preguntas(): int
    {
        return match ($this) {
            self::TEMARIO, self::ORDENANZAS => 50,
            self::PSICOTECNICO => 84,
        };
    }

    public function reglaNota(): string
    {
        return 'Son ' . $this->preguntas() . ' preguntas. Cada ' . $this->fallosPorAcierto() . ' fallos restan un acierto. Lo que dejas en blanco no suma ni resta. La nota es sobre 20.';
    }
}
