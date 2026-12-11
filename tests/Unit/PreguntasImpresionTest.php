<?php

namespace App\Tests\Unit;

use App\Service\PreguntasImpresion;
use PHPUnit\Framework\TestCase;

class PreguntasImpresionTest extends TestCase
{
    public function testPreparaPreguntasYRespuestasParaLaPlantilla(): void
    {
        $parametros = (new PreguntasImpresion())->parametros('Policía local', 'Illes Balears', [[
            'texto' => "Primera línea\n<script>",
            'opcionA' => 'Uno',
            'opcionB' => 'Dos',
            'opcionC' => 'Tres',
            'opcionD' => 'Cuatro',
            'respuestaCorrecta' => 'b',
            'retroalimentacion' => 'Porque sí',
        ], [
            'texto' => 'Segunda',
            'opcionA' => 'A',
            'opcionB' => 'B',
            'opcionC' => 'C',
            'opcionD' => 'D',
            'respuestaCorrecta' => 'A',
            'retroalimentacion' => '   ',
        ]]);

        self::assertSame('Policía local', $parametros['titulo']);
        self::assertSame('Illes Balears', $parametros['subtitulo']);
        self::assertFalse($parametros['mostrarRespuestas']);
        self::assertTrue($parametros['incluirSoluciones']);
        self::assertSame('preguntas_policia_local', $parametros['nombreArchivo']);
        self::assertCount(2, $parametros['items']);
        self::assertSame(1, $parametros['items'][0]['numero']);
        self::assertSame("Primera línea<br>\n&lt;script&gt;", $parametros['items'][0]['texto']);
        self::assertSame('B', $parametros['items'][0]['correcta']);
        self::assertSame('Porque sí', $parametros['items'][0]['solucion']);
        self::assertSame('Uno', $parametros['items'][0]['opciones']['A']);
        self::assertNull($parametros['items'][1]['solucion']);
        self::assertSame(2, $parametros['items'][1]['numero']);
    }
}
