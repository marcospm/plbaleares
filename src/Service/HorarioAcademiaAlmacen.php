<?php

namespace App\Service;

use App\Entity\HorarioAcademia;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;

class HorarioAcademiaAlmacen
{
    private const TAMANO_MAXIMO = 20 * 1024 * 1024;

    public function __construct(
        private readonly KernelInterface $kernel,
    ) {
    }

    public function validar(UploadedFile $subido): ?string
    {
        if (!$subido->isValid()) {
            return 'No se pudo subir el archivo.';
        }

        if (strtolower($subido->getClientOriginalExtension()) !== 'pdf') {
            return 'El horario de la academia tiene que ser un PDF.';
        }

        if ($subido->getSize() > self::TAMANO_MAXIMO) {
            return 'El PDF es demasiado grande. Tamaño máximo: 20 MB.';
        }

        $ruta = $subido->getPathname();
        $cabecera = is_readable($ruta) ? (string) file_get_contents($ruta, false, null, 0, 5) : '';
        if (!str_starts_with($cabecera, '%PDF-')) {
            return 'El archivo no es un PDF válido.';
        }

        return null;
    }

    public function guardar(HorarioAcademia $horario, UploadedFile $subido): ?string
    {
        $error = $this->validar($subido);
        if ($error !== null) {
            return $error;
        }

        $directorio = $this->directorio();
        if (!is_dir($directorio) && !@mkdir($directorio, 0775, true) && !is_dir($directorio)) {
            return 'No se pudo crear la carpeta de horarios.';
        }

        $anterior = $horario->getRutaArchivo();
        $nombre = sprintf(
            'horario-%d-%02d-%s.pdf',
            $horario->getAnio() ?? 0,
            $horario->getMes() ?? 0,
            bin2hex(random_bytes(8))
        );

        try {
            $subido->move($directorio, $nombre);
        } catch (FileException) {
            return 'Error al guardar el PDF.';
        }

        $horario->setRutaArchivo($nombre);
        $horario->setNombreArchivoOriginal($subido->getClientOriginalName());
        $horario->setFechaSubida(new \DateTime());

        if ($anterior !== null && $anterior !== $nombre) {
            $this->borrarArchivo($anterior);
        }

        return null;
    }

    public function borrar(HorarioAcademia $horario): void
    {
        $this->borrarArchivo($horario->getRutaArchivo());
    }

    public function rutaAbsoluta(?string $rutaArchivo): ?string
    {
        if ($rutaArchivo === null || $rutaArchivo === '') {
            return null;
        }

        $nombre = basename(str_replace('\\', '/', $rutaArchivo));
        if ($nombre === '' || $nombre === '.' || $nombre === '..' || str_contains($nombre, '..')) {
            return null;
        }

        $ruta = $this->directorio() . '/' . $nombre;
        if (!is_file($ruta) || !is_readable($ruta)) {
            return null;
        }

        return $ruta;
    }

    public function directorio(): string
    {
        return $this->kernel->getProjectDir() . '/var/horarios_academia';
    }

    private function borrarArchivo(?string $rutaArchivo): void
    {
        $ruta = $this->rutaAbsoluta($rutaArchivo);
        if ($ruta !== null) {
            unlink($ruta);
        }
    }
}
