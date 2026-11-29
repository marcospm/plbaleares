<?php

namespace App\Service;

use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Process\Process;

/**
 * Pide al lector de PDF los ejercicios de un simulacro y los deja
 * en el mismo bloque que usa la previsualización.
 */
final class ExtractorPdfPsicotecnico
{
    public function __construct(private KernelInterface $kernel)
    {
    }

    /**
     * @return array{ejercicios: list<array<string, string>>, errores: list<string>, memoria_omitida: int}
     */
    public function extraer(string $pdf, string $directorioDestino, string $prefijoUrl): array
    {
        if (!is_dir($directorioDestino) && !@mkdir($directorioDestino, 0755, true) && !is_dir($directorioDestino)) {
            return ['ejercicios' => [], 'errores' => ['No se pudo crear la carpeta de las figuras.'], 'memoria_omitida' => 0];
        }

        $python = getenv('PSICO_PYTHON') ?: 'python';
        $proceso = new Process([
            $python,
            $this->kernel->getProjectDir().'/bin/extraer_ejercicios_psicotecnico.py',
            $pdf,
            $directorioDestino,
            $prefijoUrl,
        ]);
        $proceso->setTimeout(180);
        $proceso->run();

        $json = $directorioDestino.'/ejercicios.json';
        if (!is_file($json)) {
            $detalle = trim($proceso->getErrorOutput()."\n".$proceso->getOutput());

            return ['ejercicios' => [], 'errores' => [$detalle !== '' ? $detalle : 'No se ha podido leer el PDF.'], 'memoria_omitida' => 0];
        }

        $datos = json_decode((string) file_get_contents($json), true);
        if (!is_array($datos)) {
            return ['ejercicios' => [], 'errores' => ['La lectura del PDF no ha devuelto ejercicios.'], 'memoria_omitida' => 0];
        }

        $ejercicios = [];
        foreach ($datos['ejercicios'] ?? [] as $fila) {
            if (!is_array($fila)) {
                continue;
            }
            $ejercicios[] = [
                'tipo' => (string) ($fila['tipo'] ?? ''),
                'enunciado' => (string) ($fila['enunciado'] ?? ''),
                'opcionA' => (string) ($fila['opcionA'] ?? ''),
                'opcionB' => (string) ($fila['opcionB'] ?? ''),
                'opcionC' => (string) ($fila['opcionC'] ?? ''),
                'opcionD' => (string) ($fila['opcionD'] ?? ''),
                'respuestaCorrecta' => (string) ($fila['respuestaCorrecta'] ?? ''),
                'solucion' => (string) ($fila['solucion'] ?? ''),
                'figura' => (string) ($fila['figura'] ?? ''),
            ];
        }

        $errores = [];
        foreach ($datos['errores'] ?? [] as $error) {
            if (is_string($error) && $error !== '') {
                $errores[] = $error;
            }
        }

        return [
            'ejercicios' => $ejercicios,
            'errores' => $errores,
            'memoria_omitida' => (int) ($datos['memoria_omitida'] ?? 0),
        ];
    }

    /**
     * @param list<array<string, string>> $ejercicios
     */
    public function bloque(array $ejercicios): string
    {
        $trozos = [];
        foreach ($ejercicios as $ejercicio) {
            $lineas = [
                'TIPO: '.$ejercicio['tipo'],
                'PREGUNTA: '.$this->multilinea($ejercicio['enunciado']),
            ];
            $figura = trim($ejercicio['figura']);
            if ($figura !== '') {
                $lineas[] = 'FIGURA: '.$this->linea($figura);
            }
            foreach (['A' => 'opcionA', 'B' => 'opcionB', 'C' => 'opcionC', 'D' => 'opcionD'] as $letra => $clave) {
                $lineas[] = $letra.': '.$this->linea($ejercicio[$clave]);
            }
            $lineas[] = 'CORRECTA: '.$ejercicio['respuestaCorrecta'];
            $lineas[] = 'SOLUCION: '.$this->linea($ejercicio['solucion']);
            $trozos[] = implode("\n", $lineas);
        }

        return implode("\n---\n", $trozos);
    }

    private function linea(string $texto): string
    {
        return $this->multilinea(str_replace(["\r\n", "\r", "\n"], ' ', $texto));
    }

    private function multilinea(string $texto): string
    {
        $lineas = preg_split('/\R/u', str_replace(["\r\n", "\r"], "\n", $texto)) ?: [];
        $limpias = [];
        foreach ($lineas as $linea) {
            $linea = trim(preg_replace('/[ \t]+/u', ' ', $linea) ?? '');
            if ($linea !== '') {
                $limpias[] = str_replace('---', '—', $linea);
            }
        }

        return implode("\n", $limpias);
    }
}
