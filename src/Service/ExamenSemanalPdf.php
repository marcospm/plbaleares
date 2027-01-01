<?php

namespace App\Service;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

/**
 * Genera el PDF de un examen semanal y lo entrega como descarga directa.
 */
final class ExamenSemanalPdf
{
    public function __construct(
        private Environment $twig,
        #[Autowire('%kernel.project_dir%/public')]
        private string $dirPublico,
        #[Autowire('%kernel.cache_dir%/dompdf')]
        private string $dirCache,
    ) {
    }

    /**
     * @param array<string, mixed> $parametros los de ExamenSemanalImpresion o PreguntasImpresion::parametros()
     */
    public function descarga(array $parametros): Response
    {
        return new Response($this->generar($parametros), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                $parametros['nombreArchivo'].'.pdf'
            ),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * @param array<string, mixed> $parametros
     */
    public function generar(array $parametros): string
    {
        $limite = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limite > 0 && $limite < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
        if (!is_dir($this->dirCache)) {
            @mkdir($this->dirCache, 0775, true);
        }

        $html = $this->twig->render('examen_semanal/pdf_descarga.html.twig', $parametros + [
            'logo' => $this->dirPublico.'/images/logo-bispol-pdf.jpg',
        ]);

        $opciones = new Options();
        $opciones->setIsRemoteEnabled(false);
        $opciones->setIsPhpEnabled(false);
        $opciones->setIsFontSubsettingEnabled(true);
        $opciones->setDefaultFont('DejaVu Sans');
        $opciones->setChroot([$this->dirPublico]);
        // En producción vendor/ es de solo lectura.
        $opciones->setFontCache($this->dirCache);
        $opciones->setTempDir($this->dirCache);

        // php-font-lib lanza cientos de avisos de obsolescencia en PHP 8.5.
        $nivel = error_reporting(error_reporting() & ~E_DEPRECATED);
        try {
            return $this->componer($html, $opciones);
        } finally {
            error_reporting($nivel);
        }
    }

    private function componer(string $html, Options $opciones): string
    {
        $dompdf = new Dompdf($opciones);
        $dompdf->loadHtml($this->adaptarImagenes($html), 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $lienzo = $dompdf->getCanvas();
        $fuente = $dompdf->getFontMetrics()->getFont('DejaVu Sans');
        $lienzo->page_text(
            $lienzo->get_width() - 62,
            $lienzo->get_height() - 38,
            '{PAGE_NUM} / {PAGE_COUNT}',
            $fuente,
            7,
            [0.43, 0.42, 0.47]
        );

        return (string) $dompdf->output();
    }

    /**
     * Dompdf no pinta <svg> incrustado ni resuelve rutas web: se pasan a data URI y a rutas de disco.
     */
    private function adaptarImagenes(string $html): string
    {
        $html = preg_replace_callback('~<svg\b.*?</svg>~is', static function (array $m): string {
            $svg = $m[0];
            if (!preg_match('~^<svg\b[^>]*\sxmlns\s*=~i', $svg)) {
                $svg = '<svg xmlns="http://www.w3.org/2000/svg"'.substr($svg, 4);
            }

            return '<img src="data:image/svg+xml;base64,'.base64_encode($svg).'" alt="">';
        }, $html) ?? $html;

        return preg_replace_callback('~(<img\b[^>]*?\ssrc\s*=\s*["\'])(/[^/"\'][^"\']*)~i', function (array $m): string {
            $ruta = rawurldecode((string) strtok(html_entity_decode($m[2]), '?'));
            $disco = $this->dirPublico.$ruta;

            return is_file($disco) ? $m[1].htmlspecialchars($disco, ENT_QUOTES) : $m[0];
        }, $html) ?? $html;
    }
}
