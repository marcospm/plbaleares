<?php

namespace App\Http;

use Symfony\Component\HttpFoundation\InputBag;

/** Lee un entero de un formulario. Un valor vacío o que no sea un número devuelve el valor por defecto, sin error 400. */
final class EnteroDePeticion
{
    public static function opcional(InputBag $datos, string $clave, int $porDefecto = 0): int
    {
        if (!$datos->has($clave)) {
            return $porDefecto;
        }

        $valor = $datos->all()[$clave] ?? null;
        if (!is_scalar($valor) || preg_match('/^\d+$/', (string) $valor) !== 1) {
            return $porDefecto;
        }

        return (int) $valor;
    }
}
