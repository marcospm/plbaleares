<?php

namespace App\Tests\Unit;

use App\Service\AlmacenExamenGratuito;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

class AlmacenExamenGratuitoTest extends TestCase
{
    private string $proyecto;

    protected function setUp(): void
    {
        $this->proyecto = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'examenes-gratuitos-' . bin2hex(random_bytes(4));
        mkdir($this->proyecto);
    }

    protected function tearDown(): void
    {
        $this->borrarDirectorio($this->proyecto);
    }

    public function testGuardaYLocalizaSoloDentroDeLaCarpeta(): void
    {
        $almacen = $this->almacen();
        $pdf = $this->pdfTemporal();
        $subido = new UploadedFile($pdf, 'Tema 1.pdf', 'application/pdf', null, true);

        $nombre = $almacen->guardar($subido, new AsciiSlugger());

        self::assertMatchesRegularExpression('/^tema-1-[a-f0-9]{16}\.pdf$/', $nombre);
        $ruta = $almacen->ruta($nombre);
        self::assertFileExists($ruta);

        $fuera = $this->proyecto . DIRECTORY_SEPARATOR . 'secreto.pdf';
        file_put_contents($fuera, 'no tocar');
        $almacen->borrar('../secreto.pdf');
        $almacen->borrar('..\\secreto.pdf');
        self::assertFileExists($fuera);

        self::assertTrue($almacen->borrar($nombre));
        self::assertFileDoesNotExist($ruta);
        self::assertTrue($almacen->borrar($nombre));
    }

    public function testRechazaUnArchivoQueNoEsPdf(): void
    {
        $almacen = $this->almacen();
        $txt = $this->proyecto . DIRECTORY_SEPARATOR . 'notas.txt';
        file_put_contents($txt, 'esto no es un pdf');
        $subido = new UploadedFile($txt, 'notas.txt', 'text/plain', null, true);

        $this->expectException(\InvalidArgumentException::class);
        $almacen->guardar($subido, new AsciiSlugger());
    }

    private function almacen(): AlmacenExamenGratuito
    {
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn($this->proyecto);

        return new AlmacenExamenGratuito($kernel);
    }

    private function pdfTemporal(): string
    {
        $ruta = $this->proyecto . DIRECTORY_SEPARATOR . 'origen.pdf';
        file_put_contents($ruta, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");

        return $ruta;
    }

    private function borrarDirectorio(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $elementos = scandir($dir);
        if ($elementos === false) {
            return;
        }

        foreach ($elementos as $elemento) {
            if ($elemento === '.' || $elemento === '..') {
                continue;
            }
            $ruta = $dir . DIRECTORY_SEPARATOR . $elemento;
            if (is_dir($ruta)) {
                $this->borrarDirectorio($ruta);
            } else {
                unlink($ruta);
            }
        }

        rmdir($dir);
    }
}
