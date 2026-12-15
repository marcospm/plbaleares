<?php

namespace App\Tests\Unit;

use App\Http\EnteroDePeticion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\InputBag;

class EnteroDePeticionTest extends TestCase
{
    public function testUnValorVacioNoProvocaError(): void
    {
        $datos = new InputBag(['dificultad' => '', 'categoria' => '']);

        self::assertSame(0, EnteroDePeticion::opcional($datos, 'dificultad'));
        self::assertSame(0, EnteroDePeticion::opcional($datos, 'categoria'));
    }

    public function testAceptaElIdentificadorYUsaElDefectoSiFalta(): void
    {
        $datos = new InputBag(['dificultad' => '12']);

        self::assertSame(12, EnteroDePeticion::opcional($datos, 'dificultad'));
        self::assertSame(7, EnteroDePeticion::opcional($datos, 'ausente', 7));
    }
}
