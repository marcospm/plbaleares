<?php

namespace App\Service;

/**
 * Lee el bloque pegado de ejercicios psicotécnicos, el mismo tipo de texto
 * que se previsualiza antes de publicar un examen semanal.
 * Cada ejercicio va separado por una línea ---.
 */
final class BloqueEjerciciosPsicotecnico
{
    public const MAXIMO = 200;

    public function __construct(private TiposEjercicioPsicotecnico $tipos)
    {
    }

    /**
     * @return array{
     *     ejercicios: list<array{
     *         numero: int,
     *         tipo: string,
     *         enunciado: string,
     *         figura: string,
     *         opcionA: string,
     *         opcionB: string,
     *         opcionC: string,
     *         opcionD: string,
     *         respuestaCorrecta: string,
     *         solucion: string
     *     }>,
     *     errores: list<string>
     * }
     */
    public function parsear(string $texto, ?string $tipoPorDefecto = null): array
    {
        $texto = str_replace(["\r\n", "\r"], "\n", trim($texto));
        if ($texto === '') {
            return ['ejercicios' => [], 'errores' => ['Pega el bloque de ejercicios.']];
        }

        $defecto = $tipoPorDefecto !== null && $this->tipos->es($tipoPorDefecto) ? $tipoPorDefecto : null;
        $trozos = preg_split('/^\s*---\s*$/m', $texto) ?: [];
        $ejercicios = [];
        $errores = [];
        $numero = 0;
        $tipoAnterior = $defecto;

        foreach ($trozos as $trozo) {
            $trozo = trim($trozo);
            if ($trozo === '' || preg_match('/^```[\w-]*$/', $trozo)) {
                continue;
            }

            $campos = $this->leerCampos($trozo);
            if ($campos === null) {
                continue;
            }

            ++$numero;
            if (($campos['__duplicada'] ?? '') === '1') {
                $errores[] = 'Bloque '.$numero.': hay más de un enunciado. Separa cada ejercicio con una línea ---.';
                continue;
            }

            $tipoTexto = trim($campos['TIPO'] ?? '');
            $tipo = $tipoTexto === '' ? $tipoAnterior : $this->resolverTipo($tipoTexto);
            if ($tipo === null) {
                $errores[] = 'Bloque '.$numero.': el tipo no es válido. Usa memoria, verbal, numerico, abstracto, espacial o atencion.';
            } else {
                $tipoAnterior = $tipo;
            }

            $faltan = [];
            foreach (['PREGUNTA' => 'el enunciado', 'A' => 'la opción A', 'B' => 'la opción B', 'C' => 'la opción C', 'D' => 'la opción D', 'SOLUCION' => 'la solución'] as $clave => $nombre) {
                if (trim($campos[$clave] ?? '') === '') {
                    $faltan[] = $nombre;
                }
            }
            if ($faltan !== []) {
                $errores[] = 'Bloque '.$numero.': faltan '.implode(', ', $faltan).'.';
            }

            $correcta = $this->normalizarCorrecta($campos['CORRECTA'] ?? '');
            if (!in_array($correcta, ['A', 'B', 'C', 'D'], true)) {
                $errores[] = 'Bloque '.$numero.': la respuesta correcta tiene que ser A, B, C o D.';
            }

            $figura = trim($campos['FIGURA'] ?? '');
            if ($figura !== '' && preg_match('/<\s*script\b|javascript\s*:|\bon\w+\s*=/i', $figura)) {
                $errores[] = 'Bloque '.$numero.': la figura no puede incluir código ejecutable.';
            }

            if ($tipo === null || $faltan !== [] || !in_array($correcta, ['A', 'B', 'C', 'D'], true) || ($figura !== '' && preg_match('/<\s*script\b|javascript\s*:|\bon\w+\s*=/i', $figura))) {
                continue;
            }

            $ejercicios[] = [
                'numero' => $numero,
                'tipo' => $tipo,
                'enunciado' => trim($campos['PREGUNTA']),
                'figura' => $figura,
                'opcionA' => trim($campos['A']),
                'opcionB' => trim($campos['B']),
                'opcionC' => trim($campos['C']),
                'opcionD' => trim($campos['D']),
                'respuestaCorrecta' => $correcta,
                'solucion' => trim($campos['SOLUCION']),
            ];
        }

        if ($numero > self::MAXIMO) {
            return [
                'ejercicios' => [],
                'errores' => ['Un lote admite como máximo '.self::MAXIMO.' ejercicios. Has pegado '.$numero.'.'],
            ];
        }

        if ($numero === 0 && $errores === []) {
            $errores[] = 'No se encontró ningún ejercicio. Separa cada uno con --- y usa las etiquetas TIPO, PREGUNTA, A, B, C, D, CORRECTA y SOLUCION.';
        }

        return ['ejercicios' => $ejercicios, 'errores' => $errores];
    }

    public function resolverTipo(string $texto): ?string
    {
        $canon = $this->canon($texto);
        $canon = preg_replace('/^\d+\s*[.)-]\s*/', '', $canon) ?? $canon;
        foreach ($this->tipos->todos() as $clave => $nombre) {
            if ($canon === $this->canon($clave) || $canon === $this->canon($nombre)) {
                return $clave;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>|null
     */
    private function leerCampos(string $trozo): ?array
    {
        $campos = [];
        $actual = null;
        $tiene = false;

        foreach (preg_split('/\n/', $trozo) ?: [] as $linea) {
            $limpia = trim($linea);
            if ($limpia === '' || str_starts_with($limpia, '```')) {
                continue;
            }

            if (preg_match('/^(?:[\s>#`*_-]*)(TIPO|PREGUNTA|FIGURA|A|B|C|D|CORRECTA|SOLUCION|EXPLICACION)(?:[*_`]*)\s*[:)]\s*(.*)$/iu', $limpia, $coincidencias)) {
                $tiene = true;
                $clave = strtoupper($coincidencias[1]);
                if ($clave === 'EXPLICACION') {
                    $clave = 'SOLUCION';
                }
                if ($clave === 'PREGUNTA' && isset($campos['PREGUNTA'])) {
                    $campos['__duplicada'] = '1';
                }
                $campos[$clave] = trim($coincidencias[2]);
                $actual = $clave;
                continue;
            }

            if ($actual !== null && $limpia !== '') {
                $campos[$actual] = trim($campos[$actual]."\n".$limpia);
            }
        }

        return $tiene ? $campos : null;
    }

    private function normalizarCorrecta(string $valor): string
    {
        if (preg_match('/^([ABCD])\b/iu', trim($valor), $coincidencias)) {
            return strtoupper($coincidencias[1]);
        }

        return '';
    }

    private function canon(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return trim(preg_replace('/\s+/u', ' ', $texto) ?? '');
    }
}
