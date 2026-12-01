<?php

namespace App\Controller;

use App\Entity\ExamenGratuito;
use App\Form\ExamenGratuitoType;
use App\Repository\ExamenGratuitoRepository;
use App\Service\AlmacenExamenGratuito;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\String\Slugger\SluggerInterface;

#[Route('/admin/examenes-gratuitos')]
#[IsGranted('ROLE_ADMIN')]
class ExamenGratuitoController extends AbstractController
{
    public function __construct(
        private readonly AlmacenExamenGratuito $almacen,
    ) {
    }

    #[Route('/', name: 'app_examen_gratuito_index', methods: ['GET'])]
    public function index(ExamenGratuitoRepository $examenGratuitoRepository): Response
    {
        return $this->render('examen_gratuito/index.html.twig', [
            'examenes' => $examenGratuitoRepository->findParaAdmin(),
        ]);
    }

    #[Route('/new', name: 'app_examen_gratuito_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        SluggerInterface $slugger,
    ): Response {
        $examen = new ExamenGratuito();
        $form = $this->createForm(ExamenGratuitoType::class, $examen, ['require_file' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $archivo = $form->get('archivoPDF')->getData();
            if (!$archivo instanceof UploadedFile) {
                $this->addFlash('error', 'Debes subir un archivo PDF.');

                return $this->render('examen_gratuito/form.html.twig', [
                    'examen' => $examen,
                    'form' => $form,
                    'titulo' => 'Nuevo examen gratuito',
                ]);
            }

            $error = $this->asignarPdf($examen, $archivo, $slugger);
            if ($error !== null) {
                $this->addFlash('error', $error);

                return $this->render('examen_gratuito/form.html.twig', [
                    'examen' => $examen,
                    'form' => $form,
                    'titulo' => 'Nuevo examen gratuito',
                ]);
            }

            $entityManager->persist($examen);
            $entityManager->flush();
            $this->addFlash('success', $examen->isActivo()
                ? 'Examen publicado. Ya se puede descargar en la página pública.'
                : 'Examen guardado. Está oculto hasta que lo publiques.');

            return $this->redirectToRoute('app_examen_gratuito_index');
        }

        return $this->render('examen_gratuito/form.html.twig', [
            'examen' => $examen,
            'form' => $form,
            'titulo' => 'Nuevo examen gratuito',
        ]);
    }

    #[Route('/{id}/edit', name: 'app_examen_gratuito_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(
        Request $request,
        ExamenGratuito $examen,
        EntityManagerInterface $entityManager,
        SluggerInterface $slugger,
    ): Response {
        $form = $this->createForm(ExamenGratuitoType::class, $examen, ['require_file' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $archivo = $form->get('archivoPDF')->getData();
            if ($archivo instanceof UploadedFile) {
                $error = $this->asignarPdf($examen, $archivo, $slugger);
                if ($error !== null) {
                    $this->addFlash('error', $error);

                    return $this->render('examen_gratuito/form.html.twig', [
                        'examen' => $examen,
                        'form' => $form,
                        'titulo' => 'Editar examen gratuito',
                    ]);
                }
            }

            $entityManager->flush();
            $this->addFlash('success', 'Examen actualizado.');

            return $this->redirectToRoute('app_examen_gratuito_index');
        }

        return $this->render('examen_gratuito/form.html.twig', [
            'examen' => $examen,
            'form' => $form,
            'titulo' => 'Editar examen gratuito',
        ]);
    }

    #[Route('/{id}', name: 'app_examen_gratuito_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(
        Request $request,
        ExamenGratuito $examen,
        EntityManagerInterface $entityManager,
    ): Response {
        if ($this->isCsrfTokenValid('delete' . $examen->getId(), $request->getPayload()->getString('_token'))) {
            try {
                $borrado = $this->almacen->borrar($examen->getNombreArchivo());
            } catch (\RuntimeException $e) {
                $this->addFlash('error', $e->getMessage());

                return $this->redirectToRoute('app_examen_gratuito_index');
            }
            if (!$borrado) {
                $this->addFlash('error', 'No se pudo borrar el PDF. La carpeta no tiene permisos de escritura.');

                return $this->redirectToRoute('app_examen_gratuito_index');
            }
            $entityManager->remove($examen);
            $entityManager->flush();
            $this->addFlash('success', 'Examen eliminado.');
        }

        return $this->redirectToRoute('app_examen_gratuito_index');
    }

    private function asignarPdf(ExamenGratuito $examen, UploadedFile $archivo, SluggerInterface $slugger): ?string
    {
        try {
            $nuevo = $this->almacen->guardar($archivo, $slugger);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        } catch (\RuntimeException $e) {
            return $e->getMessage() !== ''
                ? $e->getMessage()
                : 'No se pudo guardar el PDF. Revisa que la carpeta tenga permisos de escritura.';
        }

        $anterior = $examen->getNombreArchivo();
        $examen->setNombreArchivo($nuevo);
        if ($anterior !== null && $anterior !== $nuevo) {
            $this->almacen->borrar($anterior);
        }

        return null;
    }
}
