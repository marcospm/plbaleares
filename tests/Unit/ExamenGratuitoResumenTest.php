<?php

namespace App\Tests\Unit;

use App\Entity\ExamenGratuito;
use App\Entity\TipoExamenGratuito;
use PHPUnit\Framework\TestCase;

class ExamenGratuitoResumenTest extends TestCase
{
    public function testDescribeElExamenParaQuienLlegaDeCero(): void
    {
        $temario = (new ExamenGratuito())->setNombre('Test 30 Temas')->setTipo(TipoExamenGratuito::TEMARIO);
        $psico = (new ExamenGratuito())->setNombre('Test psico')->setTipo(TipoExamenGratuito::PSICOTECNICO);
        $inca = (new ExamenGratuito())->setNombre('Test OOMM Inca')->setTipo(TipoExamenGratuito::ORDENANZAS);
        $sinLugar = (new ExamenGratuito())->setNombre('Test OOMM')->setTipo(TipoExamenGratuito::ORDENANZAS);

        self::assertSame('50 preguntas del temario general', $temario->getResumen());
        self::assertSame('84 preguntas de psicotécnicos', $psico->getResumen());
        self::assertSame('50 preguntas de las ordenanzas de Inca', $inca->getResumen());
        self::assertSame('50 preguntas de ordenanzas municipales', $sinLugar->getResumen());
    }
}
