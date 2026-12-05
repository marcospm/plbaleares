<?php

namespace App\Tests\Unit;

use App\Entity\ConfiguracionNota;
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
        $this->calculadora = $this->calculadoraCon(4, 3);
    }

    private function calculadoraCon(int $fallosExamen, int $fallosPsicotecnico): CalculadoraNotaGratuita
    {
        $fila = (new ConfiguracionNota())
            ->setFallosExamen($fallosExamen)
            ->setFallosPsicotecnico($fallosPsicotecnico);
        $repositorio = $this->createStub(ConfiguracionNotaRepository::class);
        $repositorio->method('actual')->willReturn($fila);

        return new CalculadoraNotaGratuita(new CalculoNota($repositorio));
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

    public function testUsaLaConfiguracionDelAdminSiCambiaLosFallos(): void
    {
        $calculadora = $this->calculadoraCon(5, 4);

        $temario = $calculadora->calcular(TipoExamenGratuito::TEMARIO, '40', '8');
        $psico = $calculadora->calcular(TipoExamenGratuito::PSICOTECNICO, '40', '8');

        self::assertSame(15.36, $temario['nota']);
        self::assertSame(9.05, $psico['nota']);
    }
}
