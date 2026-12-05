<?php

namespace App\Service;

use App\Entity\TipoExamenGratuito;
use App\Repository\ConfiguracionNotaRepository;

/**
 * Nota sobre 20. Cada acierto vale 20 dividido entre el total.
 * Cada grupo de fallos configurado resta el valor de un acierto.
 * Lo que se deja en blanco no suma ni resta.
 */
final class CalculoNota
{
    public function __construct(private ConfiguracionNotaRepository $configuracion)
    {
    }

    public function fallosExamen(): int
    {
        return max(1, $this->configuracion->actual()->getFallosExamen());
    }

    public function fallosPsicotecnico(): int
    {
        return max(1, $this->configuracion->actual()->getFallosPsicotecnico());
    }

    public function fallosDe(TipoExamenGratuito $tipo): int
    {
        return $tipo === TipoExamenGratuito::PSICOTECNICO
            ? $this->fallosPsicotecnico()
            : $this->fallosExamen();
    }

    public function notaExamen(int $aciertos, int $errores, int $total): float
    {
        return $this->nota($aciertos, $errores, $total, $this->configuracion->actual()->getFallosExamen());
    }

    public function notaPsicotecnico(int $aciertos, int $errores, int $total): float
    {
        return $this->nota($aciertos, $errores, $total, $this->configuracion->actual()->getFallosPsicotecnico());
    }

    public function nota(int $aciertos, int $errores, int $total, int $fallosPorAcierto): float
    {
        if ($aciertos + $errores <= 0 || $total <= 0) {
            return 0.0;
        }

        $fallosPorAcierto = max(1, $fallosPorAcierto);
        $porAcierto = 20 / $total;
        $nota = ($aciertos * $porAcierto) - ($errores * ($porAcierto / $fallosPorAcierto));

        return max(0, min(20, round($nota, 2)));
    }
}
