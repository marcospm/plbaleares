<?php

namespace App\Controller;

use App\Entity\EjercicioPsicotecnico;
use App\Entity\MensajeEjercicioPsicotecnico;
use App\Entity\User;
use App\Service\NotificacionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class EjercicioPsicotecnicoErrorController extends AbstractController
{
    #[Route('/psicotecnico/ejercicio/{id}/reportar', name: 'app_ejercicio_psicotecnico_reportar', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_USER')]
    public function reportar(
        EjercicioPsicotecnico $ejercicio,
        Request $request,
        EntityManagerInterface $entityManager,
        NotificacionService $notificaciones,
    ): Response {
        $volver = $request->headers->get('referer');
        $destino = is_string($volver) && str_starts_with($volver, $request->getSchemeAndHttpHost())
            ? $volver
            : $this->generateUrl('app_examen_psicotecnico_iniciar');

        if ($this->isGranted('ROLE_PROFESOR') || $this->isGranted('ROLE_ADMIN')) {
            $this->addFlash('error', 'El reporte de errores es para los alumnos.');

            return $this->redirect($destino);
        }
        if (!$this->isCsrfTokenValid('reportar_error_ejercicio_'.$ejercicio->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

            return $this->redirect($destino);
        }

        $texto = trim($request->getPayload()->getString('mensaje'));
        $alumno = $this->getUser();
        if ($texto === '' || !$alumno instanceof User) {
            $this->addFlash('error', 'Escribe qué está mal en el ejercicio.');

            return $this->redirect($destino);
        }

        $mensaje = new MensajeEjercicioPsicotecnico();
        $mensaje->setEjercicio($ejercicio);
        $mensaje->setAutor($alumno);
        $mensaje->setMensaje($texto);
        $entityManager->persist($mensaje);
        $entityManager->flush();

        try {
            $notificaciones->crearNotificacionErrorEjercicio($ejercicio, $alumno, $texto);
        } catch (\Throwable) {
            $this->addFlash('error', 'El reporte se ha guardado, pero no se ha podido avisar a los profesores.');

            return $this->redirect($destino);
        }

        $this->addFlash('success', 'Error reportado. Los profesores y administradores han sido avisados.');

        return $this->redirect($destino);
    }
}
