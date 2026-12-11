<?php

namespace App\Service;

/**
 * Datos de la vista imprimible BISPOL a partir de preguntas aún no guardadas.
 */
final class PreguntasImpresion
{
    /**
     * @param list<array<string, mixed>> $preguntas
     * @return array{
     *     titulo: string,
     *     items: list<array<string, mixed>>,
     *     mostrarRespuestas: bool,
     *     incluirSoluciones: bool,
     *     nombreArchivo: string,
     *     subtitulo: string,
     *     avisoDescarga: string
     * }
     */
    public function parametros(string $titulo, string $subtitulo, array $preguntas): array
    {
        $titulo = trim($titulo) !== '' ? trim($titulo) : 'Preguntas';
        $items = [];
        $numero = 1;
        foreach ($preguntas as $pregunta) {
            if (!is_array($pregunta)) {
                continue;
            }
            $texto = trim((string) ($pregunta['texto'] ?? ''));
            if ($texto === '') {
                continue;
            }
            $solucion = trim((string) ($pregunta['retroalimentacion'] ?? ''));
            $items[] = [
                'numero' => $numero,
                'texto' => $this->html($texto),
                'figura' => null,
                'opciones' => [
                    'A' => $this->html((string) ($pregunta['opcionA'] ?? '')),
                    'B' => $this->html((string) ($pregunta['opcionB'] ?? '')),
                    'C' => $this->html((string) ($pregunta['opcionC'] ?? '')),
                    'D' => $this->html((string) ($pregunta['opcionD'] ?? '')),
                ],
                'correcta' => strtoupper(trim((string) ($pregunta['respuestaCorrecta'] ?? ''))),
                'solucion' => $solucion === '' ? null : $this->html($solucion),
            ];
            ++$numero;
        }

        $plano = strtr(mb_strtolower($titulo), [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u',
        ]);
        $nombre = preg_replace('/[^a-z0-9]+/', '_', $plano) ?: 'preguntas';
        $nombre = trim((string) $nombre, '_');

        return [
            'titulo' => $titulo,
            'items' => $items,
            'mostrarRespuestas' => false,
            'incluirSoluciones' => true,
            'nombreArchivo' => 'preguntas_'.($nombre !== '' ? $nombre : 'preguntas'),
            'subtitulo' => trim($subtitulo),
            'avisoDescarga' => 'En el cuadro de impresión elige «Guardar como PDF».',
        ];
    }

    private function html(string $texto): string
    {
        return nl2br(htmlspecialchars($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), false);
    }
}
