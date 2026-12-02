<?php

namespace App\Tests\Unit;

use App\Service\ResumenRanking;
use PHPUnit\Framework\TestCase;

class ResumenRankingTest extends TestCase
{
    public function testCalculaPuestoMediaYPorcentaje(): void
    {
        $resumen = (new ResumenRanking())->resumir([
            ['alias' => 'Águila Serena', 'nota' => 18.0, 'mia' => false],
            ['alias' => 'Halcón Sereno', 'nota' => 15.5, 'mia' => true],
            ['alias' => 'Lince Ágil', 'nota' => 15.5, 'mia' => false],
            ['alias' => 'Roble Firme', 'nota' => 10.0, 'mia' => false],
        ]);

        self::assertSame(4, $resumen['total']);
        self::assertSame(14.75, $resumen['media']);
        self::assertSame(2, $resumen['puesto']);
        self::assertSame(33, $resumen['porEncima']);
        self::assertSame('Halcón Sereno', $resumen['filas'][1]['alias']);
        self::assertTrue($resumen['filas'][1]['mia']);
        self::assertSame(1, $resumen['filas'][0]['puesto']);
    }

    public function testSinNotasNoHayPuesto(): void
    {
        $resumen = (new ResumenRanking())->resumir([]);

        self::assertSame(0, $resumen['total']);
        self::assertNull($resumen['media']);
        self::assertNull($resumen['puesto']);
        self::assertNull($resumen['porEncima']);
        self::assertSame([], $resumen['filas']);
    }

    public function testUnaSolaNotaNoSeComparaConNadie(): void
    {
        $resumen = (new ResumenRanking())->resumir([
            ['alias' => 'Nube Clara', 'nota' => 12.0, 'mia' => true],
        ]);

        self::assertSame(1, $resumen['puesto']);
        self::assertNull($resumen['porEncima']);
    }
}
