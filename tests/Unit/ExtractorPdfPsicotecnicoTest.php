<?php

namespace App\Tests\Unit;

use App\Service\BloqueEjerciciosPsicotecnico;
use App\Service\ExtractorPdfPsicotecnico;
use App\Service\TiposEjercicioPsicotecnico;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\KernelInterface;

class ExtractorPdfPsicotecnicoTest extends TestCase
{
    public function testElBloqueDelPdfSePuedePrevisualizar(): void
    {
        $extractor = new ExtractorPdfPsicotecnico($this->createStub(KernelInterface::class));
        $bloque = $extractor->bloque([[
            'tipo' => 'abstracto',
            'enunciado' => '¿Qué figura falta?',
            'opcionA' => 'Figura A',
            'opcionB' => 'Figura B',
            'opcionC' => 'Figura C',
            'opcionD' => 'Figura D',
            'respuestaCorrecta' => 'B',
            'solucion' => 'Lo negro pasa a blanco.',
            'figura' => '<img src="/psicotecnico_figuras/abc/43.png" alt="Ejercicio 43">',
        ]]);

        $resultado = (new BloqueEjerciciosPsicotecnico(new TiposEjercicioPsicotecnico()))->parsear($bloque);

        self::assertSame([], $resultado['errores']);
        self::assertSame('abstracto', $resultado['ejercicios'][0]['tipo']);
        self::assertSame('B', $resultado['ejercicios'][0]['respuestaCorrecta']);
        self::assertStringContainsString('43.png', $resultado['ejercicios'][0]['figura']);
    }
}
