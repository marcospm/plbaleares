<?php

namespace App\Controller;

use App\Repository\ConfiguracionNotaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class ConfiguracionNotaController extends AbstractController
{
    #[Route('/admin/configuracion/notas', name: 'app_configuracion_nota', methods: ['GET', 'POST'])]
    public function editar(Request $request, ConfiguracionNotaRepository $configuracion, EntityManagerInterface $entityManager): Response
    {
        $fila = $configuracion->actual();
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('configuracion_nota', $request->getPayload()->getString('_token'))) {
                $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

                return $this->redirectToRoute('app_configuracion_nota');
            }

            $examen = $request->getPayload()->getInt('fallos_examen');
            $psico = $request->getPayload()->getInt('fallos_psicotecnico');
            if ($examen < 1 || $examen > 20 || $psico < 1 || $psico > 20) {
                $this->addFlash('error', 'El número de fallos tiene que estar entre 1 y 20.');

                return $this->redirectToRoute('app_configuracion_nota');
            }

            $fila->setFallosExamen($examen);
            $fila->setFallosPsicotecnico($psico);
            $entityManager->flush();
            $this->addFlash('success', 'El cálculo de las notas ha quedado guardado. Los exámenes que se terminen a partir de ahora usarán estos valores.');

            return $this->redirectToRoute('app_configuracion_nota');
        }

        return $this->render('configuracion_nota/editar.html.twig', [
            'fallosExamen' => $fila->getFallosExamen(),
            'fallosPsicotecnico' => $fila->getFallosPsicotecnico(),
        ]);
    }
}
