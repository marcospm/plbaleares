<?php

namespace App\Service;

/**
 * Reparte los ejercicios del test entre los tipos elegidos.
 * Si un tipo no llega al cupo, el hueco se cubre con los demás.
 */
final class SeleccionEjerciciosPsicotecnico
{
    /**
     * @param array<string, list<int>> $idsPorTipo
     *
     * @return list<int>
     */
    public function repartir(array $idsPorTipo, int $total): array
    {
        if ($idsPorTipo === []) {
            throw new \InvalidArgumentException('Selecciona al menos un tipo de ejercicio.');
        }
        if ($total < 1) {
            throw new \InvalidArgumentException('El número de ejercicios tiene que ser al menos 1.');
        }

        $bolsas = [];
        $disponibles = 0;
        foreach ($idsPorTipo as $tipo => $ids) {
            $limpios = [];
            foreach ($ids as $id) {
                $limpios[] = (int) $id;
            }
            $limpios = array_values(array_unique($limpios));
            shuffle($limpios);
            $bolsas[(string) $tipo] = $limpios;
            $disponibles += count($limpios);
        }

        if ($disponibles < $total) {
            throw new \InvalidArgumentException('Solo hay '.$disponibles.' ejercicios con ese tipo y esa dificultad.');
        }

        $tipos = array_keys($bolsas);
        $n = count($tipos);
        $base = intdiv($total, $n);
        $resto = $total % $n;
        $elegidos = [];
        $faltan = 0;
        $sobrantes = [];

        foreach ($tipos as $indice => $tipo) {
            $cupo = $base + ($indice < $resto ? 1 : 0);
            $tomar = array_splice($bolsas[$tipo], 0, $cupo);
            $elegidos = array_merge($elegidos, $tomar);
            $faltan += $cupo - count($tomar);
            $sobrantes = array_merge($sobrantes, $bolsas[$tipo]);
        }

        if ($faltan > 0) {
            shuffle($sobrantes);
            $elegidos = array_merge($elegidos, array_slice($sobrantes, 0, $faltan));
        }

        shuffle($elegidos);

        return array_values($elegidos);
    }

    public function minutos(int $preguntas): int
    {
        return max(1, (int) round($preguntas * 10 / 14));
    }
}
