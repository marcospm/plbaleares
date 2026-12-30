<?php

namespace App\Tests\Unit;

use App\Entity\HorarioAcademia;
use App\Service\HorarioAcademiaAlmacen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;

class HorarioAcademiaAlmacenTest extends TestCase
{
    private string $proyecto;

    protected function setUp(): void
    {
        $this->proyecto = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'horarios-academia-' . bin2hex(random_bytes(4));
        mkdir($this->proyecto);
    }

    protected function tearDown(): void
    {
        $this->borrarDirectorio($this->proyecto);
    }

    public function testGuardaSustituyeYBorraElPdf(): void
    {
        $almacen = $this->almacen();
        $horario = (new HorarioAcademia())->setMes(12)->setAnio(2026);

        $primero = $this->pdfTemporal('primero.pdf');
        $error = $almacen->guardar($horario, new UploadedFile($primero, 'diciembre.pdf', 'application/pdf', null, true));
        self::assertNull($error);
        $rutaPrimera = $almacen->rutaAbsoluta($horario->getRutaArchivo());
        self::assertNotNull($rutaPrimera);
        self::assertFileExists($rutaPrimera);

        $segundo = $this->pdfTemporal('segundo.pdf');
        $error = $almacen->guardar($horario, new UploadedFile($segundo, 'diciembre-nuevo.pdf', 'application/pdf', null, true));
        self::assertNull($error);
        self::assertFileDoesNotExist($rutaPrimera);
        $rutaSegunda = $almacen->rutaAbsoluta($horario->getRutaArchivo());
        self::assertNotNull($rutaSegunda);
        self::assertFileExists($rutaSegunda);
        self::assertSame('diciembre-nuevo.pdf', $horario->getNombreArchivoOriginal());

        $almacen->borrar($horario);
        self::assertFileDoesNotExist($rutaSegunda);
    }

    public function testRechazaUnArchivoQueNoEsPdf(): void
    {
        $almacen = $this->almacen();
        $txt = $this->proyecto . DIRECTORY_SEPARATOR . 'notas.txt';
        file_put_contents($txt, 'esto no es un pdf');
        $subido = new UploadedFile($txt, 'notas.txt', 'text/plain', null, true);

        self::assertSame('El horario de la academia tiene que ser un PDF.', $almacen->validar($subido));
    }

    public function testNoSaleDeLaCarpetaDeHorarios(): void
    {
        $almacen = $this->almacen();
        $fuera = $this->proyecto . DIRECTORY_SEPARATOR . 'secreto.pdf';
        file_put_contents($fuera, "%PDF-1.4\n");

        self::assertNull($almacen->rutaAbsoluta('../secreto.pdf'));
        self::assertNull($almacen->rutaAbsoluta('..\\secreto.pdf'));
        self::assertFileExists($fuera);
    }

    private function almacen(): HorarioAcademiaAlmacen
    {
        $kernel = $this->createStub(KernelInterface::class);
        $kernel->method('getProjectDir')->willReturn($this->proyecto);

        return new HorarioAcademiaAlmacen($kernel);
    }

    private function pdfTemporal(string $nombre): string
    {
        $ruta = $this->proyecto . DIRECTORY_SEPARATOR . $nombre;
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
