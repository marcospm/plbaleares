<?php

namespace App\Controller;

use App\Entity\HorarioAcademia;
use App\Entity\User;
use App\Form\HorarioAcademiaType;
use App\Repository\HorarioAcademiaRepository;
use App\Service\HorarioAcademiaAlmacen;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/horario-academia')]
#[IsGranted('ROLE_ADMIN')]
class HorarioAcademiaController extends AbstractController
{
    public function __construct(
        private readonly HorarioAcademiaAlmacen $almacen,
    ) {
    }

    #[Route('/', name: 'app_horario_academia_index', methods: ['GET', 'POST'])]
    public function index(
        Request $request,
        HorarioAcademiaRepository $horarioRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        $horario = new HorarioAcademia();
        $horario->setMes((int) date('n'));
        $horario->setAnio((int) date('Y'));

        $form = $this->createForm(HorarioAcademiaType::class, $horario);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $usuario = $this->getUser();
            if (!$usuario instanceof User) {
                throw $this->createAccessDeniedException();
            }

            $subido = $form->get('archivo')->getData();
            if (!$subido instanceof UploadedFile) {
                $this->addFlash('error', 'Sube el PDF del horario de la academia.');
            } else {
                $existente = $horarioRepository->findPorMes((int) $horario->getMes(), (int) $horario->getAnio());
                $destino = $existente ?? $horario;
                $destino->setMes((int) $horario->getMes());
                $destino->setAnio((int) $horario->getAnio());
                $destino->setSubidoPor($usuario);

                $error = $this->almacen->guardar($destino, $subido);
                if ($error !== null) {
                    $this->addFlash('error', $error);
                } else {
                    if ($existente === null) {
                        $entityManager->persist($destino);
                    }
                    $entityManager->flush();
                    $this->addFlash('success', $existente === null
                        ? 'Horario de ' . $destino->getEtiqueta() . ' publicado. Los alumnos ya pueden verlo en Planificación.'
                        : 'Horario de ' . $destino->getEtiqueta() . ' sustituido. Los alumnos verán el PDF nuevo.');

                    return $this->redirectToRoute('app_horario_academia_index');
                }
            }
        }

        return $this->render('horario_academia/index.html.twig', [
            'horarios' => $horarioRepository->findOrdenados(),
            'form' => $form,
        ]);
    }

    #[Route('/{id}/pdf', name: 'app_horario_academia_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function pdf(HorarioAcademia $horario): Response
    {
        return $this->respuestaPdf($horario);
    }

    #[Route('/{id}/eliminar', name: 'app_horario_academia_eliminar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function eliminar(
        Request $request,
        HorarioAcademia $horario,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('eliminar_horario_academia' . $horario->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'No se pudo eliminar el horario.');

            return $this->redirectToRoute('app_horario_academia_index');
        }

        $etiqueta = $horario->getEtiqueta();
        $this->almacen->borrar($horario);
        $entityManager->remove($horario);
        $entityManager->flush();

        $this->addFlash('success', 'Horario de ' . $etiqueta . ' eliminado.');

        return $this->redirectToRoute('app_horario_academia_index');
    }

    private function respuestaPdf(HorarioAcademia $horario): BinaryFileResponse
    {
        $ruta = $this->almacen->rutaAbsoluta($horario->getRutaArchivo());
        if ($ruta === null) {
            throw $this->createNotFoundException('No se encontró el PDF del horario.');
        }

        $nombre = basename(str_replace('\\', '/', (string) $horario->getNombreArchivoOriginal()));
        if ($nombre === '' || $nombre === '.' || $nombre === '..') {
            $nombre = 'horario-academia-' . $horario->getAnio() . '-' . sprintf('%02d', $horario->getMes() ?? 0) . '.pdf';
        }
        if (!str_ends_with(strtolower($nombre), '.pdf')) {
            $nombre .= '.pdf';
        }

        $response = new BinaryFileResponse($ruta);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $nombre);

        return $response;
    }
}
