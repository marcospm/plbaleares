<?php

namespace App\Service;

/**
 * Las filas tienen que llegar ya ordenadas de mejor a peor nota.
 */
final class ResumenRanking
{
    /**
     * @param list<array{alias: string, nota: float, mia: bool}> $filas
     * @return array{
     *     filas: list<array{puesto: int, alias: string, nota: float, mia: bool}>,
     *     total: int,
     *     media: ?float,
     *     puesto: ?int,
     *     porEncima: ?int
     * }
     */
    public function resumir(array $filas): array
    {
        $total = count($filas);
        $suma = 0.0;
        $puesto = null;
        $notaMia = null;
        $salida = [];

        foreach ($filas as $indice => $fila) {
            $puestoFila = $indice + 1;
            $salida[] = [
                'puesto' => $puestoFila,
                'alias' => $fila['alias'],
                'nota' => $fila['nota'],
                'mia' => $fila['mia'],
            ];
            $suma += $fila['nota'];
            if ($fila['mia'] && $puesto === null) {
                $puesto = $puestoFila;
                $notaMia = $fila['nota'];
            }
        }

        $porEncima = null;
        if ($puesto !== null && $total > 1 && $notaMia !== null) {
            $inferiores = 0;
            foreach ($filas as $fila) {
                if ($fila['nota'] < $notaMia) {
                    $inferiores++;
                }
            }
            $porEncima = (int) round(100 * $inferiores / ($total - 1));
        }

        return [
            'filas' => $salida,
            'total' => $total,
            'media' => $total > 0 ? round($suma / $total, 2) : null,
            'puesto' => $puesto,
            'porEncima' => $porEncima,
        ];
    }
}
