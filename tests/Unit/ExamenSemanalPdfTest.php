<?php

namespace App\Tests\Unit;

use App\Entity\ExamenSemanal;
use App\Service\ExamenSemanalPdf;
use PHPUnit\Framework\TestCase;
use Smalot\PdfParser\Parser;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class ExamenSemanalPdfTest extends TestCase
{
    public function testEntregaElExamenComoDescargaPdf(): void
    {
        $respuesta = $this->servicio()->descarga($this->parametros(false));

        self::assertSame('application/pdf', $respuesta->headers->get('Content-Type'));
        self::assertSame(
            'attachment; filename=examen_semanal_valldemossa.pdf',
            $respuesta->headers->get('Content-Disposition')
        );

        $pdf = (new Parser())->parseContent((string) $respuesta->getContent());
        self::assertCount(2, $pdf->getPages());
        self::assertStringContainsString('¿Qué plazo fija el artículo?', $pdf->getText());
        self::assertStringContainsString('Diez días', $pdf->getText());
        self::assertStringNotContainsString('Porque lo dice la ley', $pdf->getText());
    }

    public function testEntregaLasSoluciones(): void
    {
        $pdf = (new Parser())->parseContent($this->servicio()->generar($this->parametros(true)));

        self::assertStringContainsString('Porque lo dice la ley', $pdf->getText());
        self::assertStringNotContainsString('Diez días', $pdf->getText());
    }

    public function testIncrustaLasFigurasSvg(): void
    {
        $parametros = $this->parametros(false);
        $sinFigura = $this->servicio()->generar($parametros);
        $parametros['items'][0]['figura'] = '<svg width="80" height="40" viewBox="0 0 80 40"><rect x="5" y="5" width="70" height="30" fill="#ff0000"/></svg>';
        $conFigura = $this->servicio()->generar($parametros);

        self::assertGreaterThan(strlen($sinFigura), strlen($conFigura));
        self::assertStringNotContainsString('Image not found', (new Parser())->parseContent($conFigura)->getText());
    }

    /**
     * @return array<string, mixed>
     */
    private function parametros(bool $respuestas): array
    {
        return [
            'examenSemanal' => (new ExamenSemanal())->setNombre('Semanal Valldemossa'),
            'items' => [[
                'numero' => 1,
                'texto' => '¿Qué plazo fija el artículo?',
                'figura' => null,
                'opciones' => ['A' => 'Diez días', 'B' => 'Dos', 'C' => 'Tres', 'D' => 'Cuatro'],
                'correcta' => 'A',
                'solucion' => 'Porque lo dice la ley',
            ]],
            'mostrarRespuestas' => $respuestas,
            'nombreArchivo' => 'examen_semanal_valldemossa',
            'subtitulo' => 'Valldemossa',
        ];
    }

    private function servicio(): ExamenSemanalPdf
    {
        $raiz = dirname(__DIR__, 2);

        return new ExamenSemanalPdf(
            new Environment(new FilesystemLoader($raiz.'/templates'), ['strict_variables' => true]),
            $raiz.'/public',
            sys_get_temp_dir().'/bispol_dompdf_test'
        );
    }
}
