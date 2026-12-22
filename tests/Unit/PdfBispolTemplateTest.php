<?php

namespace App\Tests\Unit;

use App\Entity\ExamenSemanal;
use App\Service\PreguntasImpresion;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

class PdfBispolTemplateTest extends TestCase
{
    public function testRenderizaPreguntasPegadasSinExamenSemanal(): void
    {
        $parametros = (new PreguntasImpresion())->parametros('Preguntas', 'Valldemossa 2026', [[
            'texto' => '¿Cuál es el plazo?',
            'opcionA' => 'Diez días',
            'opcionB' => 'Quince días',
            'opcionC' => 'Veinte días',
            'opcionD' => 'Treinta días',
            'respuestaCorrecta' => 'C',
            'retroalimentacion' => 'El artículo 12 fija veinte días.',
        ]]);

        $html = $this->twig()->render('examen_semanal/pdf_bispol.html.twig', $parametros);

        self::assertStringContainsString('<title>Preguntas</title>', $html);
        self::assertStringContainsString('<h1>Preguntas</h1>', $html);
        self::assertStringContainsString('VALLDEMOSSA 2026', $html);
        self::assertStringContainsString('¿Cuál es el plazo?', $html);
        self::assertStringContainsString('★ SOLUCIONES', $html);
    }

    public function testRenderizaExamenSemanalSinTitulo(): void
    {
        $examen = new ExamenSemanal();
        $examen->setNombre('Semanal Valldemossa');

        $html = $this->twig()->render('examen_semanal/pdf_bispol.html.twig', [
            'examenSemanal' => $examen,
            'items' => [[
                'numero' => 1,
                'texto' => 'Pregunta de examen',
                'figura' => null,
                'opciones' => ['A' => 'Uno', 'B' => 'Dos', 'C' => 'Tres', 'D' => 'Cuatro'],
                'correcta' => 'A',
                'solucion' => 'Porque sí',
            ]],
            'mostrarRespuestas' => false,
            'nombreArchivo' => 'examen_semanal_valldemossa',
            'subtitulo' => 'Valldemossa',
        ]);

        self::assertStringContainsString('<title>Semanal Valldemossa</title>', $html);
        self::assertStringContainsString('<h1>Semanal Valldemossa</h1>', $html);
        self::assertStringContainsString('Pregunta de examen', $html);
    }

    private function twig(): Environment
    {
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 2).'/templates'), [
            'strict_variables' => true,
        ]);
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => '/'.$path));
        $twig->addFunction(new TwigFunction('absolute_url', static fn (string $path): string => 'http://localhost'.$path));

        return $twig;
    }
}
