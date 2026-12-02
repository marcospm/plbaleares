<?php

namespace App\Service;

use App\Entity\TipoExamenGratuito;

/**
 * Nota sobre 20. Temario y ordenanzas tienen 50 preguntas; el psicotécnico, 84.
 * Cada acierto vale 20 partido por esas preguntas.
 * En temario y ordenanzas, cada 4 fallos restan un acierto.
 * En el psicotécnico, cada 3 fallos restan un acierto.
 * Lo que se deja en blanco no suma ni resta.
 */
final class CalculadoraNotaGratuita
{
    public function __construct(private readonly CalculoNota $calculo)
    {
    }

    /**
     * @return array{ok: true, aciertos: int, errores: int, total: int, nota: float}|array{ok: false, error: string}
     */
    public function calcular(TipoExamenGratuito $tipo, mixed $aciertos, mixed $errores): array
    {
        $aciertosOk = $this->entero($aciertos);
        $erroresOk = $this->entero($errores);
        $totalOk = $tipo->preguntas();

        if ($aciertosOk === null || $erroresOk === null) {
            return ['ok' => false, 'error' => 'Escribe los aciertos y los fallos con números enteros.'];
        }

        if ($aciertosOk > $totalOk || $erroresOk > $totalOk || $aciertosOk + $erroresOk > $totalOk) {
            return ['ok' => false, 'error' => 'Los aciertos más los fallos no pueden superar las ' . $totalOk . ' preguntas del examen.'];
        }

        return [
            'ok' => true,
            'aciertos' => $aciertosOk,
            'errores' => $erroresOk,
            'total' => $totalOk,
            'nota' => $this->calculo->nota($aciertosOk, $erroresOk, $totalOk, $tipo->fallosPorAcierto()),
        ];
    }

    private function entero(mixed $valor): ?int
    {
        if (is_int($valor)) {
            return $valor >= 0 && $valor <= 999 ? $valor : null;
        }

        if (!is_string($valor) || preg_match('/^(?:0|[1-9]\d{0,2})$/', $valor) !== 1) {
            return null;
        }

        return (int) $valor;
    }
}
