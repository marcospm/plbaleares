<?php

namespace App\Tests\Unit;

use App\Entity\TipoExamenGratuito;
use App\Repository\ConfiguracionNotaRepository;
use App\Service\CalculoNota;
use App\Service\CalculadoraNotaGratuita;
use PHPUnit\Framework\TestCase;

class CalculadoraNotaGratuitaTest extends TestCase
{
    private CalculadoraNotaGratuita $calculadora;

    protected function setUp(): void
    {
        $calculadora = new CalculadoraNotaGratuita(new CalculoNota($this->createStub(ConfiguracionNotaRepository::class)));
        $this->calculadora = $calculadora;
    }

    public function testTemarioYOrdenanzasRestanUnAciertoCadaCuatroFallos(): void
    {
        foreach ([TipoExamenGratuito::TEMARIO, TipoExamenGratuito::ORDENANZAS] as $tipo) {
            $resultado = $this->calculadora->calcular($tipo, '40', '8');

            self::assertTrue($resultado['ok']);
            self::assertSame(15.2, $resultado['nota']);
        }
    }

    public function testPsicotecnicoRestaUnAciertoCadaTresFallos(): void
    {
        $resultado = $this->calculadora->calcular(TipoExamenGratuito::PSICOTECNICO, '40', '8');

        self::assertTrue($resultado['ok']);
        self::assertSame(84, $resultado['total']);
        self::assertSame(8.89, $resultado['nota']);
    }

    public function testLoEnBlancoNoSumaNiResta(): void
    {
        $conBlancos = $this->calculadora->calcular(TipoExamenGratuito::TEMARIO, 40, 0);
        $completo = $this->calculadora->calcular(TipoExamenGratuito::TEMARIO, 50, 0);

        self::assertSame(50, $conBlancos['total']);
        self::assertSame(16.0, $conBlancos['nota']);
        self::assertSame(20.0, $completo['nota']);
    }

    public function testLaNotaNoBajaDeCeroNiPasaDeVeinte(): void
    {
        $suelo = $this->calculadora->calcular(TipoExamenGratuito::PSICOTECNICO, 10, 40);
        $techo = $this->calculadora->calcular(TipoExamenGratuito::ORDENANZAS, 50, 0);

        self::assertSame(0.0, $suelo['nota']);
        self::assertSame(20.0, $techo['nota']);
    }

    public function testRechazaCifrasQueNoCuadran(): void
    {
        self::assertFalse($this->calculadora->calcular(TipoExamenGratuito::TEMARIO, '10.5', '0')['ok']);
        self::assertFalse($this->calculadora->calcular(TipoExamenGratuito::TEMARIO, '40', '20')['ok']);
        self::assertFalse($this->calculadora->calcular(TipoExamenGratuito::PSICOTECNICO, '80', '10')['ok']);
        self::assertFalse($this->calculadora->calcular(TipoExamenGratuito::TEMARIO, '', '0')['ok']);
    }

    public function testTodoEnBlancoEsUnCero(): void
    {
        $resultado = $this->calculadora->calcular(TipoExamenGratuito::TEMARIO, 0, 0);

        self::assertTrue($resultado['ok']);
        self::assertSame(0.0, $resultado['nota']);
    }
}
