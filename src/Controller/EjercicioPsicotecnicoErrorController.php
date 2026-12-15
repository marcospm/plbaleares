<?php

namespace App\Controller;

use App\Entity\EjercicioPsicotecnico;
use App\Entity\MensajeEjercicioPsicotecnico;
use App\Entity\User;
use App\Service\NotificacionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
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
        $mensaje->setEsRespuesta(false);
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

    #[Route('/psicotecnico/ejercicio/mensaje/{id}/responder', name: 'app_ejercicio_psicotecnico_responder', methods: ['POST'], requirements: ['id' => '\d+'])]
    #[IsGranted('ROLE_ADMIN')]
    public function responder(
        MensajeEjercicioPsicotecnico $mensaje,
        Request $request,
        EntityManagerInterface $entityManager,
        NotificacionService $notificaciones,
    ): JsonResponse {
        $token = $request->getPayload()->getString('_token');
        if ($token === '' || !$this->isCsrfTokenValid('responder_mensaje_ejercicio_'.$mensaje->getId(), $token)) {
            return new JsonResponse(['success' => false, 'error' => 'Token CSRF inválido.'], Response::HTTP_FORBIDDEN);
        }

        $respuestaTexto = trim($request->getPayload()->getString('respuesta'));
        if ($respuestaTexto === '') {
            return new JsonResponse(['success' => false, 'error' => 'La respuesta no puede estar vacía.'], Response::HTTP_BAD_REQUEST);
        }

        $profesor = $this->getUser();
        if (!$profesor instanceof User) {
            return new JsonResponse(['success' => false, 'error' => 'Debes estar autenticado para responder.'], Response::HTTP_UNAUTHORIZED);
        }
        if ($mensaje->isEsRespuesta()) {
            return new JsonResponse(['success' => false, 'error' => 'No se puede responder a una respuesta.'], Response::HTTP_BAD_REQUEST);
        }

        $ejercicio = $mensaje->getEjercicio();
        if (!$ejercicio instanceof EjercicioPsicotecnico) {
            return new JsonResponse(['success' => false, 'error' => 'El ejercicio de este reporte ya no existe.'], Response::HTTP_NOT_FOUND);
        }

        $respuesta = new MensajeEjercicioPsicotecnico();
        $respuesta->setEjercicio($ejercicio);
        $respuesta->setAutor($profesor);
        $respuesta->setMensaje($respuestaTexto);
        $respuesta->setMensajePadre($mensaje);
        $respuesta->setEsRespuesta(true);
        $mensaje->addRespuesta($respuesta);

        $entityManager->persist($respuesta);
        $entityManager->flush();

        $autorOriginal = $mensaje->getAutor();
        if (
            $autorOriginal instanceof User
            && $autorOriginal->getId() !== $profesor->getId()
            && !in_array('ROLE_PROFESOR', $autorOriginal->getRoles(), true)
            && !in_array('ROLE_ADMIN', $autorOriginal->getRoles(), true)
        ) {
            $notificaciones->crearNotificacionRespuestaEjercicio($ejercicio, $autorOriginal, $profesor, $respuestaTexto);
        }

        return new JsonResponse([
            'success' => true,
            'respuesta' => [
                'id' => $respuesta->getId(),
                'mensaje' => $respuesta->getMensaje(),
            ],
        ]);
    }
}
