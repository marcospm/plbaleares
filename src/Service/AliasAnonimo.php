<?php

namespace App\Service;

/**
 * Nombres de dos palabras que propone la página. No los elige quien hace el examen,
 * así no se repiten ni se pueden usar para identificarse de verdad.
 */
final class AliasAnonimo
{
    private const NOMBRES_M = [
        'Halcón', 'Lince', 'Delfín', 'Roble', 'Olivo', 'Farol', 'Puerto', 'Río',
        'Trébol', 'Viento', 'Monte', 'Pino', 'Faro', 'Cierzo', 'Almendro', 'Naranjo',
        'Mirlo', 'Tejo', 'Zorro', 'Búho',
    ];

    private const NOMBRES_F = [
        'Águila', 'Brújula', 'Cometa', 'Nube', 'Palma', 'Estrella', 'Gaviota', 'Fuente',
        'Isla', 'Luna', 'Ola', 'Perla', 'Sierra', 'Torre', 'Rosa', 'Libélula',
        'Gacela', 'Lechuza', 'Nutria', 'Bahía',
    ];

    private const ADJ_M = [
        'Sereno', 'Ágil', 'Firme', 'Noble', 'Vivo', 'Sabio', 'Claro', 'Fiel',
        'Veloz', 'Bravo', 'Leal', 'Libre', 'Atento', 'Curioso', 'Paciente', 'Valiente',
    ];

    private const ADJ_F = [
        'Serena', 'Ágil', 'Firme', 'Noble', 'Viva', 'Sabia', 'Clara', 'Fiel',
        'Veloz', 'Brava', 'Leal', 'Libre', 'Atenta', 'Curiosa', 'Paciente', 'Valiente',
    ];

    /**
     * @param callable(list<string>): list<string> $ocupadosDe
     */
    public function sugerir(callable $ocupadosDe): string
    {
        $libre = $this->buscarLote(false, $ocupadosDe);
        if ($libre !== null) {
            return $libre;
        }

        $libre = $this->buscarLote(true, $ocupadosDe);
        if ($libre !== null) {
            return $libre;
        }

        throw new \RuntimeException('No quedan nombres anónimos libres.');
    }

    public function esValido(string $alias): bool
    {
        if (preg_match('/^(?<nombre>\p{L}+) (?<adjetivo>\p{L}+)(?: (?<numero>\d{2}))?$/u', $alias, $coincidencias) !== 1) {
            return false;
        }

        if (mb_strlen($alias) > 40) {
            return false;
        }

        $masculino = in_array($coincidencias['nombre'], self::NOMBRES_M, true)
            && in_array($coincidencias['adjetivo'], self::ADJ_M, true);
        $femenino = in_array($coincidencias['nombre'], self::NOMBRES_F, true)
            && in_array($coincidencias['adjetivo'], self::ADJ_F, true);

        return $masculino || $femenino;
    }

    /**
     * @param callable(list<string>): list<string> $ocupadosDe
     */
    private function buscarLote(bool $conNumero, callable $ocupadosDe): ?string
    {
        for ($ronda = 0; $ronda < 5; $ronda++) {
            $candidatos = $this->lote(20, $conNumero);
            $libre = $this->primeroLibre($candidatos, $ocupadosDe($candidatos));
            if ($libre !== null) {
                return $libre;
            }
        }

        return null;
    }

    /**
     * @param list<string> $candidatos
     * @param list<string> $ocupados
     */
    private function primeroLibre(array $candidatos, array $ocupados): ?string
    {
        $tomados = array_fill_keys($ocupados, true);
        foreach ($candidatos as $candidato) {
            if (!isset($tomados[$candidato])) {
                return $candidato;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function lote(int $cantidad, bool $conNumero): array
    {
        $candidatos = [];
        $intentos = 0;
        while (count($candidatos) < $cantidad && $intentos < $cantidad * 6) {
            $intentos++;
            $candidatos[$this->combinar($conNumero)] = true;
        }

        return array_keys($candidatos);
    }

    private function combinar(bool $conNumero): string
    {
        $masculino = random_int(0, 1) === 1;
        $nombres = $masculino ? self::NOMBRES_M : self::NOMBRES_F;
        $adjetivos = $masculino ? self::ADJ_M : self::ADJ_F;
        $alias = $nombres[random_int(0, count($nombres) - 1)] . ' ' . $adjetivos[random_int(0, count($adjetivos) - 1)];
        if ($conNumero) {
            $alias .= ' ' . random_int(10, 99);
        }

        return $alias;
    }
}
