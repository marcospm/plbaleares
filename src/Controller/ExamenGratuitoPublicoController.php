<?php

namespace App\Controller;

use App\Entity\ExamenGratuito;
use App\Entity\TipoExamenGratuito;
use App\Repository\ExamenGratuitoRepository;
use App\Service\AlmacenExamenGratuito;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

class ExamenGratuitoPublicoController extends AbstractController
{
    public function __construct(
        private readonly AlmacenExamenGratuito $almacen,
        private readonly SluggerInterface $slugger,
    ) {
    }

    #[Route('/examenes-gratuitos', name: 'app_examen_gratuito_publico', methods: ['GET'])]
    #[Route('/examanes-gratuitos', name: 'app_examen_gratuito_publico_typo', methods: ['GET'])]
    public function index(ExamenGratuitoRepository $examenGratuitoRepository): Response
    {
        $examenes = $examenGratuitoRepository->findPublicados();

        return $this->render('examen_gratuito/publico.html.twig', [
            'examenes' => $examenes,
            'grupos' => $this->agrupar($examenes),
        ]);
    }

    #[Route('/examenes-gratuitos/{id}/descargar', name: 'app_examen_gratuito_descargar', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function descargar(ExamenGratuito $examen, ExamenGratuitoRepository $examenGratuitoRepository): Response
    {
        if (!$examen->isActivo() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createNotFoundException('Este examen no está disponible.');
        }

        $nombreArchivo = $examen->getNombreArchivo();
        if ($nombreArchivo === null || $nombreArchivo === '') {
            throw $this->createNotFoundException('Este examen no tiene PDF.');
        }

        try {
            $ruta = $this->almacen->ruta($nombreArchivo);
        } catch (\RuntimeException) {
            throw $this->createNotFoundException('No se encontró el archivo PDF.');
        }

        $ascii = $this->slugger->slug($examen->getNombre() ?? 'examen')->lower()->toString();
        $ascii = trim($ascii, '-_.');
        if ($ascii === '') {
            $ascii = 'examen';
        }
        $visible = trim((string) preg_replace('/[\\\\\\/:*?"<>|\r\n]+/u', ' ', $examen->getNombre() ?? 'examen'));
        $visible = trim((string) preg_replace('/\s+/u', ' ', $visible));
        if ($visible === '') {
            $visible = $ascii;
        }

        if ($examen->isActivo() && !$this->isGranted('ROLE_ADMIN') && $examen->getId() !== null) {
            $examenGratuitoRepository->registrarDescarga($examen->getId());
        }

        $response = new BinaryFileResponse($ruta);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $visible . '.pdf', $ascii . '.pdf');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }

    /**
     * @param list<ExamenGratuito> $examenes
     * @return list<array{tipo: TipoExamenGratuito, examenes: list<ExamenGratuito>}>
     */
    private function agrupar(array $examenes): array
    {
        $porTipo = [];
        foreach (TipoExamenGratuito::cases() as $tipo) {
            $porTipo[$tipo->value] = [];
        }
        foreach ($examenes as $examen) {
            $porTipo[$examen->getTipo()->value][] = $examen;
        }

        $grupos = [];
        foreach (TipoExamenGratuito::cases() as $tipo) {
            if ($porTipo[$tipo->value] !== []) {
                $grupos[] = [
                    'tipo' => $tipo,
                    'examenes' => $porTipo[$tipo->value],
                ];
            }
        }

        return $grupos;
    }
}
