<?php

namespace App\Service;

/**
 * Las seis aptitudes del simulacro. El banco de ejercicios se guarda por una de estas claves.
 */
final class TiposEjercicioPsicotecnico
{
    public const TIPOS = [
        'memoria' => 'Memoria visual',
        'verbal' => 'Razonamiento verbal',
        'numerico' => 'Razonamiento numérico',
        'abstracto' => 'Razonamiento abstracto',
        'espacial' => 'Razonamiento espacial',
        'atencion' => 'Atención',
    ];

    /**
     * @return array<string, string>
     */
    public function todos(): array
    {
        return self::TIPOS;
    }

    /**
     * @return list<string>
     */
    public static function claves(): array
    {
        return array_keys(self::TIPOS);
    }

    public function es(string $tipo): bool
    {
        return isset(self::TIPOS[$tipo]);
    }

    public function nombre(string $tipo): string
    {
        return self::TIPOS[$tipo] ?? $tipo;
    }
}
