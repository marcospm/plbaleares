<?php

namespace App\Service;

/**
 * Corrección sobre 20. Cada acierto vale 20 dividido entre el total.
 * Los fallos se agrupan según la configuración y las respuestas en blanco no suman ni restan.
 */
final class CorreccionExamenPsicotecnico
{
    /**
     * @param list<array{id: int, correcta: string}> $preguntas
     * @param array<int|string, mixed>               $respuestas
     *
     * @return array{
     *     aciertos: int,
     *     errores: int,
     *     enBlanco: int,
     *     nota: float,
     *     detalle: list<array{id: int, respuesta: ?string, esCorrecta: ?bool}>
     * }
     */
    public function corregir(array $preguntas, array $respuestas, int $fallosPorAcierto = 3): array
    {
        $aciertos = 0;
        $errores = 0;
        $enBlanco = 0;
        $detalle = [];

        foreach ($preguntas as $pregunta) {
            $id = (int) $pregunta['id'];
            $dada = $respuestas[$id] ?? $respuestas[(string) $id] ?? null;
            $dada = is_string($dada) ? strtoupper(trim($dada)) : null;
            if ($dada === null || $dada === '') {
                ++$enBlanco;
                $detalle[] = ['id' => $id, 'respuesta' => null, 'esCorrecta' => null];
                continue;
            }

            $correcta = strtoupper(trim((string) $pregunta['correcta']));
            $esCorrecta = $dada === $correcta;
            if ($esCorrecta) {
                ++$aciertos;
            } else {
                ++$errores;
            }
            $detalle[] = ['id' => $id, 'respuesta' => $dada, 'esCorrecta' => $esCorrecta];
        }

        return [
            'aciertos' => $aciertos,
            'errores' => $errores,
            'enBlanco' => $enBlanco,
            'nota' => $this->nota($aciertos, $errores, count($preguntas), $fallosPorAcierto),
            'detalle' => $detalle,
        ];
    }

    /**
     * Última respuesta no vacía de cada ejercicio, en el orden de los exámenes.
     * Devuelve los que siguen fallados: un acierto posterior los quita y un
     * blanco no cambia el estado.
     *
     * @param list<array<int|string, mixed>> $respuestasPorExamen
     * @param array<int, string>             $correctas
     *
     * @return list<int>
     */
    public function idsFallados(array $respuestasPorExamen, array $correctas): array
    {
        $ultima = [];
        foreach ($respuestasPorExamen as $respuestas) {
            if (!is_array($respuestas)) {
                continue;
            }
            foreach ($respuestas as $id => $respuesta) {
                $letra = strtoupper(trim((string) $respuesta));
                if (!in_array($letra, ['A', 'B', 'C', 'D'], true)) {
                    continue;
                }
                $ultima[(int) $id] = $letra;
            }
        }

        $fallados = [];
        foreach ($ultima as $id => $letra) {
            $correcta = strtoupper(trim((string) ($correctas[$id] ?? '')));
            if ($correcta !== '' && $letra !== $correcta) {
                $fallados[] = $id;
            }
        }

        return $fallados;
    }

    public function nota(int $aciertos, int $errores, int $total, int $fallosPorAcierto = 3): float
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
