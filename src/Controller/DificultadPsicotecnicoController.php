<?php

namespace App\Controller;

use App\Entity\DificultadPsicotecnico;
use App\Form\DificultadPsicotecnicoType;
use App\Repository\ArchivoPsicotecnicoRepository;
use App\Repository\DificultadPsicotecnicoRepository;
use App\Repository\EjercicioPsicotecnicoRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/psicotecnico/dificultad')]
#[IsGranted('ROLE_ADMIN')]
class DificultadPsicotecnicoController extends AbstractController
{
    #[Route('/', name: 'app_dificultad_psicotecnico_index', methods: ['GET'])]
    public function index(
        DificultadPsicotecnicoRepository $dificultadRepository,
        EjercicioPsicotecnicoRepository $ejercicioRepository,
    ): Response {
        return $this->render('psicotecnico/dificultad_index.html.twig', [
            'dificultades' => $dificultadRepository->findOrdenadas(),
            'conteos' => $ejercicioRepository->conteoPorDificultad(),
        ]);
    }

    #[Route('/new', name: 'app_dificultad_psicotecnico_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $dificultad = new DificultadPsicotecnico();
        $form = $this->createForm(DificultadPsicotecnicoType::class, $dificultad);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($dificultad);
            $entityManager->flush();
            $this->addFlash('success', 'Nivel de dificultad creado. Ya puede usarse en los ejercicios y en los tests.');

            return $this->redirectToRoute('app_dificultad_psicotecnico_index');
        }

        return $this->render('psicotecnico/dificultad_form.html.twig', [
            'form' => $form,
            'titulo' => 'Nuevo nivel de dificultad',
        ]);
    }

    #[Route('/{id}/edit', name: 'app_dificultad_psicotecnico_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, DificultadPsicotecnico $dificultad, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(DificultadPsicotecnicoType::class, $dificultad);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', 'Nivel de dificultad actualizado.');

            return $this->redirectToRoute('app_dificultad_psicotecnico_index');
        }

        return $this->render('psicotecnico/dificultad_form.html.twig', [
            'form' => $form,
            'titulo' => 'Editar nivel de dificultad',
        ]);
    }

    #[Route('/{id}', name: 'app_dificultad_psicotecnico_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(
        Request $request,
        DificultadPsicotecnico $dificultad,
        EjercicioPsicotecnicoRepository $ejercicioRepository,
        ArchivoPsicotecnicoRepository $archivoRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        if (!$this->isCsrfTokenValid('delete'.$dificultad->getId(), $request->getPayload()->getString('_token'))) {
            return $this->redirectToRoute('app_dificultad_psicotecnico_index');
        }

        $usos = $ejercicioRepository->contarPorDificultad((int) $dificultad->getId());
        $archivos = $archivoRepository->contarPorDificultad((int) $dificultad->getId());
        if ($usos > 0 || $archivos > 0) {
            $this->addFlash('error', 'No se puede eliminar porque hay ejercicios o archivos con este nivel. Desactívalo si no quieres que salga en los tests.');

            return $this->redirectToRoute('app_dificultad_psicotecnico_index');
        }

        $entityManager->remove($dificultad);
        $entityManager->flush();
        $this->addFlash('success', 'Nivel de dificultad eliminado.');

        return $this->redirectToRoute('app_dificultad_psicotecnico_index');
    }
}
