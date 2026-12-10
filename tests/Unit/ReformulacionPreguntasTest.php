<?php

namespace App\Tests\Unit;

use App\Service\BloquePreguntasParser;
use App\Service\ReformulacionPreguntas;
use PHPUnit\Framework\TestCase;

class ReformulacionPreguntasTest extends TestCase
{
    private function servicio(): ReformulacionPreguntas
    {
        return new ReformulacionPreguntas(new BloquePreguntasParser());
    }

    public function testElPromptIncluyeCadaPreguntaYElTextoNuevo(): void
    {
        $prompt = $this->servicio()->prompt('Ley de prueba', 'Art. 5', [[
            'id' => 12,
            'texto' => "Primera línea\nsegunda",
            'opcionA' => 'Una',
            'opcionB' => 'Dos',
            'opcionC' => 'Tres',
            'opcionD' => 'Cuatro',
            'respuestaCorrecta' => 'B',
            'retroalimentacion' => 'Porque sí',
        ]], '<p>Texto <strong>vigente</strong></p>');

        self::assertStringContainsString('ORDEN: 1', $prompt);
        self::assertStringContainsString('ID: 12', $prompt);
        self::assertStringContainsString('ARTICULO: Art. 5', $prompt);
        self::assertStringContainsString('PREGUNTA: Primera línea segunda', $prompt);
        self::assertStringContainsString('CORRECTA: B', $prompt);
        self::assertStringContainsString(ReformulacionPreguntas::MARCA_TEXTO, $prompt);
        self::assertSame('Texto vigente', $this->servicio()->textoLegalDelPrompt($prompt));
    }

    public function testSoloAceptaPreguntasDeEsteArticulo(): void
    {
        $resultado = $this->servicio()->interpretar(<<<'TXT'
---
ID: 12
PREGUNTA: Enunciado nuevo
A: Una
B: Dos
C: Tres
D: Cuatro
CORRECTA: C
EXPLICACION: Según el texto nuevo.
---
---
ID: 99
PREGUNTA: De otro artículo
A: Una
B: Dos
C: Tres
D: Cuatro
CORRECTA: A
---
TXT, [12, 15]);

        self::assertCount(1, $resultado['preguntas']);
        self::assertSame(12, $resultado['preguntas'][0]['id']);
        self::assertSame('C', $resultado['preguntas'][0]['respuestaCorrecta']);
        self::assertSame([15], $resultado['ausentes']);
        self::assertNotEmpty($resultado['errores']);
    }

    public function testUnaPreguntaRepetidaNoSeActualiza(): void
    {
        $resultado = $this->servicio()->interpretar(<<<'TXT'
---
ID: 4
PREGUNTA: Primera versión
A: Una
B: Dos
C: Tres
D: Cuatro
CORRECTA: A
---
---
ID: 4
PREGUNTA: Segunda versión
A: Una
B: Dos
C: Tres
D: Cuatro
CORRECTA: B
---
TXT, [4]);

        self::assertSame([], $resultado['preguntas']);
        self::assertSame([4], $resultado['ausentes']);
        self::assertStringContainsString('más de una vez', implode(' ', $resultado['errores']));
    }
}
