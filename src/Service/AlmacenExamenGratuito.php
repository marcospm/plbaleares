<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Mime\Exception\LogicException;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Guarda los PDF de exámenes gratuitos fuera de public/,
 * para que solo se descarguen por la ruta de la aplicación.
 */
class AlmacenExamenGratuito
{
    private const MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(
        private readonly KernelInterface $kernel,
    ) {
    }

    public function guardar(UploadedFile $archivo, SluggerInterface $slugger): string
    {
        $extension = strtolower($archivo->getClientOriginalExtension());
        try {
            $mime = (string) $archivo->getMimeType();
        } catch (LogicException) {
            $mime = 'application/octet-stream';
        }
        $mimesAceptados = ['application/pdf', 'application/x-pdf', 'application/octet-stream'];
        if ($extension !== 'pdf' || !in_array($mime, $mimesAceptados, true)) {
            throw new \InvalidArgumentException('El archivo debe ser un PDF.');
        }

        $tamano = $archivo->getSize();
        if ($tamano !== false && $tamano > self::MAX_BYTES) {
            throw new \InvalidArgumentException('El PDF no puede superar los 20 MB.');
        }

        $original = pathinfo($archivo->getClientOriginalName(), PATHINFO_FILENAME);
        $seguro = trim($slugger->slug($original)->lower()->toString(), '-_.');
        if ($seguro === '') {
            $seguro = 'examen';
        }
        $seguro = substr($seguro, 0, 200);
        $nombre = $seguro . '-' . bin2hex(random_bytes(8)) . '.pdf';

        $directorio = $this->directorio();
        try {
            $archivo->move($directorio, $nombre);
        } catch (FileException $e) {
            throw new \RuntimeException('No se pudo guardar el PDF. Revisa que la carpeta tenga permisos de escritura.', 0, $e);
        }

        $destino = $directorio . DIRECTORY_SEPARATOR . $nombre;
        if (is_file($destino)) {
            @chmod($destino, 0664);
        }

        return $nombre;
    }

    /**
     * Borra el PDF. Devuelve true si ya no está (o no había nada que borrar).
     */
    public function borrar(?string $nombreArchivo): bool
    {
        if ($nombreArchivo === null || $nombreArchivo === '') {
            return true;
        }

        $ruta = $this->rutaSiExiste($nombreArchivo);
        if ($ruta === null) {
            return true;
        }

        $this->asegurarEscribible(dirname($ruta));
        if (!is_writable($ruta)) {
            @chmod($ruta, 0664);
        }
        if (@unlink($ruta)) {
            return true;
        }

        return !is_file($ruta);
    }

    public function ruta(string $nombreArchivo): string
    {
        $ruta = $this->rutaSiExiste($nombreArchivo);
        if ($ruta === null) {
            throw new \RuntimeException('No se encontró el archivo PDF.');
        }

        return $ruta;
    }

    private function rutaSiExiste(string $nombreArchivo): ?string
    {
        $base = basename(str_replace('\\', '/', $nombreArchivo));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]*\.pdf$/', $base)) {
            return null;
        }

        $dir = realpath($this->directorio());
        if ($dir === false) {
            return null;
        }

        $ruta = $dir . DIRECTORY_SEPARATOR . $base;
        if (!is_file($ruta)) {
            return null;
        }

        $real = realpath($ruta);
        if ($real === false) {
            return null;
        }

        $dirNorm = rtrim(str_replace('\\', '/', $dir), '/');
        $realNorm = str_replace('\\', '/', $real);
        if (!str_starts_with($realNorm, $dirNorm . '/')) {
            return null;
        }

        return $real;
    }

    private function directorio(): string
    {
        $dir = $this->kernel->getProjectDir() . DIRECTORY_SEPARATOR . 'var' . DIRECTORY_SEPARATOR . 'examenes-gratuitos';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('No se pudo crear la carpeta de exámenes gratuitos.');
        }

        $this->asegurarEscribible($dir);
        if (!is_writable($dir)) {
            throw new \RuntimeException('La carpeta de exámenes gratuitos no tiene permisos de escritura.');
        }

        return $dir;
    }

    private function asegurarEscribible(string $dir): void
    {
        if (is_writable($dir)) {
            return;
        }

        @chmod($dir, 0775);
        if (!is_writable($dir)) {
            @chmod($dir, 0777);
        }
    }
}
