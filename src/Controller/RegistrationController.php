<?php

namespace App\Controller;

use App\Dto\SolicitudCuentaDto;
use App\Entity\MensajeContacto;
use App\Entity\User;
use App\Form\RegistrationFormType;
use App\Form\SolicitudCuentaFormType;
use App\Service\AsignacionConvocatoriaService;
use App\Service\NotificacionService;
use App\Service\SolicitudCuentaMailService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;

class RegistrationController extends AbstractController
{
    #[Route('/register', name: 'app_register')]
    public function register(
        Request $request,
        SolicitudCuentaMailService $solicitudCuentaMailService,
        NotificacionService $notificacionService,
        EntityManagerInterface $entityManager,
    ): Response {
        $solicitud = new SolicitudCuentaDto();
        $usuario = $this->getUser();
        if ($usuario instanceof User && !$request->isMethod('POST')) {
            $solicitud->nombre = $usuario->getNombre() ?: $usuario->getUsername();
            $solicitud->email = $usuario->getEmail();
        }

        $form = $this->createForm(SolicitudCuentaFormType::class, $solicitud);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $mensaje = new MensajeContacto();
            $mensaje->setNombre((string) $solicitud->nombre);
            $mensaje->setEmail((string) $solicitud->email);
            $mensaje->setAsunto('Solicitud de cuenta');
            $texto = trim((string) $solicitud->mensaje);
            $telefono = trim((string) $solicitud->telefono);
            if ($telefono !== '') {
                $texto = "Teléfono: {$telefono}\n\n{$texto}";
            }
            $mensaje->setMensaje($texto);
            if ($usuario instanceof User) {
                $mensaje->setUsuario($usuario);
            }

            try {
                $entityManager->persist($mensaje);
                $entityManager->flush();
                $notificacionService->crearNotificacionMensajeContacto($mensaje);
            } catch (\Throwable) {
                $this->addFlash('error', 'No se pudo enviar la solicitud. Inténtalo de nuevo más tarde o escríbenos a info@bispol.es.');

                return $this->render('registration/register.html.twig', [
                    'registrationForm' => $form,
                    'enviada' => false,
                ]);
            }

            try {
                $solicitudCuentaMailService->enviarSolicitud($solicitud);
            } catch (\Throwable) {
                // El mensaje ya está en Comunicación.
            }

            return $this->redirectToRoute('app_register', ['enviada' => 1]);
        }

        return $this->render('registration/register.html.twig', [
            'registrationForm' => $form,
            'enviada' => $request->query->getBoolean('enviada'),
        ]);
    }

    /**
     * Registro clásico con creación de usuario inactivo (no usado actualmente).
     * Se mantiene por si se quiere reactivar en el futuro.
     */
    private function crearUsuarioInactivo(
        User $user,
        string $plainPassword,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $entityManager,
        NotificacionService $notificacionService,
        AsignacionConvocatoriaService $asignacionConvocatoriaService,
    ): void {
        $existingUser = $entityManager->getRepository(User::class)
            ->findOneByIncludingDeleted(['username' => $user->getUsername()]);

        if ($existingUser) {
            throw new \RuntimeException('Este nombre de usuario ya está en uso.');
        }

        if ($user->getEmail()) {
            $existingUserByEmail = $entityManager->getRepository(User::class)
                ->findOneByIncludingDeleted(['email' => $user->getEmail()]);

            if ($existingUserByEmail) {
                throw new \RuntimeException('Este email ya está registrado.');
            }
        }

        $user->setPassword($passwordHasher->hashPassword($user, $plainPassword));
        $user->setActivo(false);
        $user->setRoles(['ROLE_USER']);

        $asignacionConvocatoriaService->asignarConvocatoriasActivas($user);

        $entityManager->persist($user);
        $entityManager->flush();

        $notificacionService->crearNotificacionRegistroUsuario($user);
    }
}
