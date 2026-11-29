<?php

namespace App\Tests\Unit;

use App\Service\BloqueEjerciciosPsicotecnico;
use App\Service\TiposEjercicioPsicotecnico;
use PHPUnit\Framework\TestCase;

class BloqueEjerciciosPsicotecnicoTest extends TestCase
{
    private function parser(): BloqueEjerciciosPsicotecnico
    {
        return new BloqueEjerciciosPsicotecnico(new TiposEjercicioPsicotecnico());
    }

    public function testSeparaLosEjerciciosYHeredaElTipo(): void
    {
        $resultado = $this->parser()->parsear(<<<'TXT'
TIPO: Razonamiento verbal
PREGUNTA: Elige el sinónimo de «breve».
A: Corto
B: Lento
C: Duro
D: Raro
CORRECTA: A)
SOLUCION: Breve equivale a corto.
---
PREGUNTA: Elige el antónimo de «claro».
A: Luminoso
B: Oscuro
C: Nítido
D: Transparente
CORRECTA: B
EXPLICACION: El contrario es oscuro.
TXT);

        self::assertSame([], $resultado['errores']);
        self::assertCount(2, $resultado['ejercicios']);
        self::assertSame('verbal', $resultado['ejercicios'][0]['tipo']);
        self::assertSame('verbal', $resultado['ejercicios'][1]['tipo']);
        self::assertSame('A', $resultado['ejercicios'][0]['respuestaCorrecta']);
        self::assertSame('El contrario es oscuro.', $resultado['ejercicios'][1]['solucion']);
    }

    public function testLaFiguraConservaLasLineasYRechazaUnScript(): void
    {
        $figura = $this->parser()->parsear(<<<'TXT'
TIPO: abstracto
PREGUNTA: ¿Qué figura sigue?
FIGURA: <svg viewBox="0 0 10 10">
<rect width="10" height="10"/>
</svg>
A: Un cuadrado
B: Un círculo
C: Un triángulo
D: Una línea
CORRECTA: A
SOLUCION: La serie repite el cuadrado.
TXT);
        self::assertSame("<svg viewBox=\"0 0 10 10\">\n<rect width=\"10\" height=\"10\"/>\n</svg>", $figura['ejercicios'][0]['figura']);

        $script = $this->parser()->parsear(<<<'TXT'
TIPO: abstracto
PREGUNTA: ¿Qué figura sigue?
FIGURA: <script>alert(1)</script>
A: Un cuadrado
B: Un círculo
C: Un triángulo
D: Una línea
CORRECTA: A
SOLUCION: No debería publicarse.
TXT);
        self::assertSame([], $script['ejercicios']);
        self::assertStringContainsString('código ejecutable', $script['errores'][0]);
    }

    public function testUnBloqueIncompletoNoSePublicaYElRestoSi(): void
    {
        $resultado = $this->parser()->parsear(<<<'TXT'
TIPO: atencion
PREGUNTA: Cuenta las aes.
A: 1
B: 2
C: 3
D: 4
CORRECTA: C
SOLUCION: Hay tres.
---
TIPO: memoria
PREGUNTA: ¿De qué color era el coche?
A: Rojo
B: Azul
CORRECTA: A
TXT, 'numerico');

        self::assertCount(1, $resultado['ejercicios']);
        self::assertSame('atencion', $resultado['ejercicios'][0]['tipo']);
        self::assertStringContainsString('Bloque 2', $resultado['errores'][0]);
    }

    public function testElTipoPorDefectoCubreUnBloqueSinEtiqueta(): void
    {
        $resultado = $this->parser()->parsear(<<<'TXT'
PREGUNTA: 2, 4, 8, ¿?
A: 10
B: 12
C: 16
D: 18
CORRECTA: C
SOLUCION: Cada número es el doble del anterior.
TXT, 'numerico');

        self::assertSame([], $resultado['errores']);
        self::assertSame('numerico', $resultado['ejercicios'][0]['tipo']);
    }
}
