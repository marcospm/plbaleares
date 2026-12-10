<?php

namespace App\Service;

class ReformulacionPreguntas
{
    public const MAXIMO = 200;

    public const MARCA_TEXTO = '===== TEXTO LEGAL NUEVO =====';

    public function __construct(private BloquePreguntasParser $parser)
    {
    }

    /**
     * @param list<array{id: int, texto: string, opcionA: string, opcionB: string, opcionC: string, opcionD: string, respuestaCorrecta: string, retroalimentacion: string}> $preguntas
     */
    public function prompt(string $ley, string $articulo, array $preguntas, string $textoLegal): string
    {
        $bloques = [];
        foreach ($preguntas as $indice => $pregunta) {
            $bloques[] = implode("\n", [
                '---',
                'ORDEN: ' . ($indice + 1),
                'ID: ' . $pregunta['id'],
                'ARTICULO: ' . $articulo,
                'PREGUNTA: ' . $this->enUnaLinea($pregunta['texto']),
                'A: ' . $this->enUnaLinea($pregunta['opcionA']),
                'B: ' . $this->enUnaLinea($pregunta['opcionB']),
                'C: ' . $this->enUnaLinea($pregunta['opcionC']),
                'D: ' . $this->enUnaLinea($pregunta['opcionD']),
                'CORRECTA: ' . $pregunta['respuestaCorrecta'],
                'EXPLICACION: ' . $this->enUnaLinea($pregunta['retroalimentacion']),
                '---',
            ]);
        }

        $texto = $this->textoPlano($textoLegal);
        if ($texto === '') {
            $texto = '(pega aquí el texto legal vigente)';
        }

        return implode("\n", [
            'Reescribe todas las preguntas de abajo para que cuadren con el texto legal nuevo.',
            'Devuélvelas todas, en el mismo orden, una por bloque. El mismo ORDEN, el mismo ID y el mismo ARTICULO.',
            'Cambia PREGUNTA, A, B, C, D, CORRECTA y EXPLICACION. El texto nuevo manda si contradice lo que hay ahora.',
            'No añadas preguntas ni quites ninguna. Cuatro opciones y una sola correcta. La explicación, en una o dos frases.',
            'Responde solo con los bloques, sin título ni comentarios.',
            '',
            'Formato de cada pregunta:',
            '',
            '---',
            'ORDEN: 1',
            'ID: 123',
            'ARTICULO: ' . $articulo,
            'PREGUNTA: enunciado nuevo',
            'A: opción nueva',
            'B: opción nueva',
            'C: opción nueva',
            'D: opción nueva',
            'CORRECTA: A',
            'EXPLICACION: por qué es correcta según el texto nuevo',
            '---',
            '',
            'Artículo: ' . $articulo,
            'Ley: ' . $ley,
            '',
            'PREGUNTAS ACTUALES:',
            '',
            implode("\n", $bloques),
            '',
            self::MARCA_TEXTO,
            $texto,
        ]);
    }

    public function textoLegalDelPrompt(string $prompt): string
    {
        $posicion = strpos($prompt, self::MARCA_TEXTO);
        if ($posicion === false) {
            return '';
        }

        return trim(substr($prompt, $posicion + strlen(self::MARCA_TEXTO)));
    }

    public function textoPlano(?string $html): string
    {
        $html = str_replace(['<br>', '<br/>', '<br />', '</p>', '</div>', '</li>'], "\n", (string) $html);
        $texto = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);
        $texto = preg_replace("/[ \t]+\n/", "\n", $texto) ?? $texto;
        $texto = preg_replace("/\n{3,}/", "\n\n", $texto) ?? $texto;

        return trim($texto);
    }

    /**
     * @param list<int> $idsDelArticulo
     * @return array{preguntas: list<array{id: int, texto: string, opcionA: string, opcionB: string, opcionC: string, opcionD: string, respuestaCorrecta: string, retroalimentacion: string, linea: int}>, errores: list<string>, ausentes: list<int>}
     */
    public function interpretar(string $respuesta, array $idsDelArticulo): array
    {
        $parseado = $this->parser->parsearActualizacion($respuesta, self::MAXIMO);
        $permitidos = array_fill_keys($idsDelArticulo, true);
        $errores = $parseado['errores'];
        $vistos = [];
        $repetidos = [];

        foreach ($parseado['preguntas'] as $pregunta) {
            $id = $pregunta['id'];
            if (!isset($permitidos[$id])) {
                $errores[] = 'La pregunta ' . $id . ' no es de este artículo y no se actualizará.';
                continue;
            }
            if (isset($vistos[$id])) {
                $repetidos[$id] = true;
                continue;
            }
            $vistos[$id] = $pregunta;
        }

        foreach (array_keys($repetidos) as $id) {
            unset($vistos[$id]);
            $errores[] = 'La pregunta ' . $id . ' aparece más de una vez. No se actualizará hasta que quede una sola.';
        }

        $ausentes = [];
        foreach ($idsDelArticulo as $id) {
            if (!isset($vistos[$id])) {
                $ausentes[] = $id;
            }
        }

        return [
            'preguntas' => array_values($vistos),
            'errores' => $errores,
            'ausentes' => $ausentes,
        ];
    }

    private function enUnaLinea(string $texto): string
    {
        $texto = str_replace(["\r\n", "\r", "\n"], ' ', $texto);

        return trim(preg_replace('/\s+/', ' ', $texto) ?? $texto);
    }
}
