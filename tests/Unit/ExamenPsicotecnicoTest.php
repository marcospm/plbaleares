<?php

namespace App\Tests\Unit;

use App\Entity\ConfiguracionNota;
use App\Repository\ConfiguracionNotaRepository;
use App\Service\CalculoNota;
use App\Service\CorreccionExamenPsicotecnico;
use App\Service\SeleccionEjerciciosPsicotecnico;
use App\Service\TiposEjercicioPsicotecnico;
use PHPUnit\Framework\TestCase;

class ExamenPsicotecnicoTest extends TestCase
{
    public function testLaNotaRestaUnAciertoCadaTresFallos(): void
    {
        $correccion = $this->correccionCon(3);

        $resultado = $correccion->corregir([
            ['id' => 1, 'correcta' => 'A'],
            ['id' => 2, 'correcta' => 'b'],
            ['id' => 3, 'correcta' => 'C'],
            ['id' => 4, 'correcta' => 'D'],
        ], [
            '1' => 'a',
            2 => 'B',
            3 => 'A',
            4 => '   ',
        ]);

        self::assertSame(2, $resultado['aciertos']);
        self::assertSame(1, $resultado['errores']);
        self::assertSame(1, $resultado['enBlanco']);
        self::assertSame(8.33, $resultado['nota']);
        self::assertSame(8.75, $correccion->nota(2, 1, 4, 4));
        self::assertSame(8.75, $this->correccionCon(4)->corregir([
            ['id' => 1, 'correcta' => 'A'],
            ['id' => 2, 'correcta' => 'B'],
            ['id' => 3, 'correcta' => 'C'],
            ['id' => 4, 'correcta' => 'D'],
        ], [
            '1' => 'A',
            2 => 'B',
            3 => 'A',
            4 => '   ',
        ])['nota']);
        self::assertTrue($resultado['detalle'][0]['esCorrecta']);
        self::assertFalse($resultado['detalle'][2]['esCorrecta']);
        self::assertNull($resultado['detalle'][3]['esCorrecta']);
    }

    public function testTodoEnBlancoOTodoFalladoNoPasaDeCeroNiDeVeinte(): void
    {
        $correccion = $this->correccionCon(3);

        self::assertSame(0.0, $correccion->nota(0, 0, 10));
        self::assertSame(0.0, $correccion->nota(0, 4, 4));
        self::assertSame(20.0, $correccion->nota(5, 0, 5));
    }

    public function testReparteYCompletaCuandoUnTipoNoLlega(): void
    {
        $ids = (new SeleccionEjerciciosPsicotecnico())->repartir([
            'verbal' => [1],
            'numerico' => [2, 3, 4, 5],
        ], 4);

        self::assertCount(4, array_unique($ids));
        self::assertContains(1, $ids);
        self::assertCount(3, array_diff($ids, [1]));
        foreach ($ids as $id) {
            self::assertContains($id, [1, 2, 3, 4, 5]);
        }
    }

    public function testNoReparteSiNoHayBastantesEjercicios(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Solo hay 2 ejercicios');

        (new SeleccionEjerciciosPsicotecnico())->repartir([
            'verbal' => [1],
            'numerico' => [2],
        ], 4);
    }

    public function testElTiempoOrientativoSaleDeCatorceEjerciciosCadaDiezMinutos(): void
    {
        $seleccion = new SeleccionEjerciciosPsicotecnico();

        self::assertSame(10, $seleccion->minutos(14));
        self::assertSame(20, $seleccion->minutos(28));
        self::assertSame(1, $seleccion->minutos(1));
    }

    public function testUnAciertoPosteriorQuitaElEjercicioDeLasFalladas(): void
    {
        $correccion = $this->correccionCon(3);

        $fallados = $correccion->idsFallados([
            [4 => 'A', 5 => 'B'],
            [4 => 'C', 9 => '   '],
        ], [
            4 => 'C',
            5 => 'A',
        ]);

        self::assertSame([5], $fallados);
    }

    private function correccionCon(int $fallosPsicotecnico): CorreccionExamenPsicotecnico
    {
        $fila = (new ConfiguracionNota())->setFallosPsicotecnico($fallosPsicotecnico);
        $repositorio = $this->createStub(ConfiguracionNotaRepository::class);
        $repositorio->method('actual')->willReturn($fila);

        return new CorreccionExamenPsicotecnico(new CalculoNota($repositorio));
    }

    public function testLosTiposMantienenElOrdenDelSimulacro(): void
    {
        self::assertSame(
            ['memoria', 'verbal', 'numerico', 'abstracto', 'espacial', 'atencion'],
            (new TiposEjercicioPsicotecnico())->claves(),
        );
    }
}
