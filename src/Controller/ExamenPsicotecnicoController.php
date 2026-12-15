<?php

namespace App\Controller;

use App\Entity\DificultadPsicotecnico;
use App\Http\EnteroDePeticion;
use App\Entity\EjercicioPsicotecnico;
use App\Entity\ExamenBorrador;
use App\Entity\ExamenPsicotecnico;
use App\Entity\ExamenSemanal;
use App\Entity\User;
use App\Repository\DificultadPsicotecnicoRepository;
use App\Repository\EjercicioPsicotecnicoRepository;
use App\Repository\ExamenPsicotecnicoRepository;
use App\Service\CalculoNota;
use App\Service\CorreccionExamenPsicotecnico;
use App\Service\SeleccionEjerciciosPsicotecnico;
use App\Service\TiposEjercicioPsicotecnico;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class ExamenPsicotecnicoController extends AbstractController
{
    private const SESION = 'examen_psicotecnico';
    private const TIPO_BORRADOR = 'psicotecnico';

    /** @var list<int> */
    private const NUMEROS = [5, 10, 20, 30, 40, 50, 60, 70, 80, 90, 100];

    /** @var list<int> */
    private const TIEMPOS = [30, 45, 60, 75, 90, 120];

    public function __construct(
        private TiposEjercicioPsicotecnico $tipos,
        private SeleccionEjerciciosPsicotecnico $seleccion,
        private CorreccionExamenPsicotecnico $correccion,
        private DificultadPsicotecnicoRepository $dificultades,
        private EjercicioPsicotecnicoRepository $ejercicios,
        private ExamenPsicotecnicoRepository $examenes,
        private EntityManagerInterface $entityManager,
        private CalculoNota $calculoNota,
    ) {
    }

    #[Route('/psicotecnicos/test/semanal/{id}', name: 'app_examen_psicotecnico_semanal', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function empezarSemanal(ExamenSemanal $examenSemanal, SessionInterface $session): Response
    {
        if ($this->isGranted('ROLE_PROFESOR') || $this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('Esta ruta es solo para alumnos.');
        }
        if (!$examenSemanal->isPsicotecnico() || !$examenSemanal->isActivo() || $examenSemanal->isBorrador()) {
            throw $this->createNotFoundException();
        }
        if (!$examenSemanal->estaDisponible()) {
            $this->addFlash('error', 'Este examen no está disponible en este momento.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        $usuario = $this->usuario();
        if (!$examenSemanal->visiblePara($usuario)) {
            throw $this->createAccessDeniedException('Este examen no está asignado a tu usuario.');
        }

        $hecho = $this->examenes->findOneBy(['usuario' => $usuario, 'examenSemanal' => $examenSemanal]);
        if ($hecho instanceof ExamenPsicotecnico) {
            $this->addFlash('error', 'Ya has realizado este examen semanal.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        $borrador = $this->entityManager->getRepository(ExamenBorrador::class)->findOneBy([
            'usuario' => $usuario,
            'examenSemanal' => $examenSemanal,
            'tipoExamen' => self::TIPO_BORRADOR,
        ]);
        if ($borrador instanceof ExamenBorrador) {
            $config = $borrador->getConfig();
            $datos = [
                'ids' => $borrador->getPreguntasIds(),
                'respuestas' => $borrador->getRespuestas(),
                'dificultad_id' => $config['dificultad_id'] ?? null,
                'dificultad_nombre' => (string) ($config['dificultad_nombre'] ?? ''),
                'tipos' => is_array($config['tipos'] ?? null) ? $config['tipos'] : [],
                'numero' => count($borrador->getPreguntasIds()),
                'minutos' => (int) ($config['minutos'] ?? 60),
                'modo_estudio' => false,
                'solo_falladas' => false,
                'bloqueadas' => is_array($config['bloqueadas'] ?? null) ? $config['bloqueadas'] : [],
                'pregunta_actual' => max(1, $borrador->getPreguntaActual()),
                'borrador_id' => $borrador->getId(),
                'examen_semanal_id' => $examenSemanal->getId(),
                'tiempo_restante' => $borrador->getTiempoRestante(),
            ];
            $session->set(self::SESION, $datos);

            return $this->redirectToRoute('app_examen_psicotecnico_pregunta', ['numero' => $datos['pregunta_actual']]);
        }

        $ids = $examenSemanal->getEjerciciosIds();
        if ($ids === []) {
            $this->addFlash('error', 'Este examen no tiene ejercicios.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }
        $tipos = [];
        foreach ($this->ejercicios->findByIds($ids) as $ejercicio) {
            $tipo = (string) $ejercicio->getTipo();
            if ($tipo !== '' && !in_array($tipo, $tipos, true)) {
                $tipos[] = $tipo;
            }
        }
        $minutos = $this->seleccion->minutos(count($ids));
        $datos = [
            'ids' => $ids,
            'respuestas' => [],
            'dificultad_id' => $examenSemanal->getDificultadPsicotecnico()?->getId(),
            'dificultad_nombre' => (string) $examenSemanal->getDificultadLabel(),
            'tipos' => $tipos,
            'numero' => count($ids),
            'minutos' => $minutos,
            'modo_estudio' => false,
            'solo_falladas' => false,
            'bloqueadas' => [],
            'pregunta_actual' => 1,
            'examen_semanal_id' => $examenSemanal->getId(),
        ];
        $datos['borrador_id'] = $this->guardarBorrador($datos, $minutos * 60);
        $session->set(self::SESION, $datos);

        return $this->redirectToRoute('app_examen_psicotecnico_pregunta', ['numero' => 1]);
    }

    #[Route('/psicotecnicos/test', name: 'app_examen_psicotecnico_iniciar', methods: ['GET', 'POST'])]
    public function iniciar(Request $request, SessionInterface $session): Response
    {
        if ($respuesta = $this->soloAlumnos()) {
            return $respuesta;
        }
        if ($request->isMethod('GET')) {
            $session->remove(self::SESION);
        }

        $activas = $this->dificultades->findActivas();
        $seleccion = array_keys($this->tipos->todos());
        $primera = $activas[0] ?? null;
        $dificultadId = $primera?->getId() ?? 0;
        $numero = 20;
        $minutos = 60;
        $modoEstudio = false;
        $soloFalladas = false;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('examen_psicotecnico_iniciar', $request->getPayload()->getString('_token'))) {
                $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

                return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
            }

            $seleccion = $this->normalizarTipos($request->getPayload()->all('tipos'));
            $dificultadId = EnteroDePeticion::opcional($request->getPayload(), 'dificultad');
            $numero = $request->getPayload()->getInt('numero', 0);
            $minutos = $request->getPayload()->getInt('minutos', 0);
            $modoEstudio = $request->getPayload()->getBoolean('modo_estudio');
            $soloFalladas = $request->getPayload()->getBoolean('solo_falladas');
            $dificultad = $this->dificultades->find($dificultadId);
            $error = $this->validarInicio($seleccion, $dificultad, $numero, $minutos);

            if ($error === null && $dificultad instanceof DificultadPsicotecnico) {
                $bolsas = $this->bolsas($seleccion, (int) $dificultad->getId(), $soloFalladas);
                $disponibles = 0;
                foreach ($bolsas as $idsTipo) {
                    $disponibles += count($idsTipo);
                }
                if ($disponibles < 1) {
                    $error = $soloFalladas
                        ? 'No tienes ejercicios fallados con esa selección.'
                        : 'No hay ejercicios con ese tipo y esa dificultad.';
                } else {
                    if ($disponibles < $numero) {
                        $this->addFlash('info', 'Solo hay '.$disponibles.' ejercicios disponibles. El test se hará con todos.');
                        $numero = $disponibles;
                    }
                    try {
                        $ids = $this->seleccion->repartir($bolsas, $numero);
                        $datos = [
                            'ids' => $ids,
                            'respuestas' => [],
                            'dificultad_id' => $dificultad->getId(),
                            'dificultad_nombre' => (string) $dificultad->getNombre(),
                            'tipos' => $seleccion,
                            'numero' => $numero,
                            'minutos' => $minutos,
                            'modo_estudio' => $modoEstudio,
                            'solo_falladas' => $soloFalladas,
                            'bloqueadas' => [],
                            'pregunta_actual' => 1,
                        ];
                        $datos['borrador_id'] = $this->guardarBorrador($datos, $minutos * 60);
                        $session->set(self::SESION, $datos);

                        return $this->redirectToRoute('app_examen_psicotecnico_pregunta', ['numero' => 1]);
                    } catch (\InvalidArgumentException $e) {
                        $error = $e->getMessage();
                    }
                }
            }

            if ($error !== null) {
                $this->addFlash('error', $error);
            }
        }

        return $this->render('examen_psicotecnico/iniciar.html.twig', [
            'tipos' => $this->tipos->todos(),
            'dificultades' => $activas,
            'conteos' => $this->conteos($activas),
            'seleccion' => $seleccion,
            'dificultadId' => $dificultadId,
            'numero' => in_array($numero, self::NUMEROS, true) ? $numero : 20,
            'minutos' => in_array($minutos, self::TIEMPOS, true) ? $minutos : 60,
            'modoEstudio' => $modoEstudio,
            'soloFalladas' => $soloFalladas,
            'numeros' => self::NUMEROS,
            'tiempos' => self::TIEMPOS,
            'borradores' => $this->borradores(),
            'fallosPorAcierto' => $this->calculoNota->fallosPsicotecnico(),
        ]);
    }

    #[Route('/psicotecnicos/test/continuar/{id}', name: 'app_examen_psicotecnico_continuar', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function continuar(int $id, SessionInterface $session): Response
    {
        if ($respuesta = $this->soloAlumnos()) {
            return $respuesta;
        }
        $borrador = $this->borradorPropio($id);
        if (!$borrador instanceof ExamenBorrador) {
            $this->addFlash('error', 'Borrador no encontrado.');

            return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
        }

        $semanal = $borrador->getExamenSemanal();
        if ($semanal instanceof ExamenSemanal) {
            if (!$semanal->isPsicotecnico() || !$semanal->isActivo() || $semanal->isBorrador() || !$semanal->estaDisponible()) {
                $this->addFlash('error', 'Este examen semanal no está abierto.');

                return $this->redirectToRoute('app_examen_semanal_alumno_index');
            }
        }

        $config = $borrador->getConfig();
        $ids = array_map('intval', $borrador->getPreguntasIds());
        $session->set(self::SESION, [
            'ids' => $ids,
            'respuestas' => $borrador->getRespuestas(),
            'dificultad_id' => $config['dificultad_id'] ?? null,
            'dificultad_nombre' => (string) ($config['dificultad_nombre'] ?? ''),
            'tipos' => is_array($config['tipos'] ?? null) ? $config['tipos'] : [],
            'numero' => count($ids),
            'minutos' => (int) ($config['minutos'] ?? 60),
            'modo_estudio' => (bool) ($config['modo_estudio'] ?? false),
            'solo_falladas' => (bool) ($config['solo_falladas'] ?? false),
            'bloqueadas' => array_map('intval', is_array($config['bloqueadas'] ?? null) ? $config['bloqueadas'] : []),
            'borrador_id' => $borrador->getId(),
            'pregunta_actual' => $borrador->getPreguntaActual() ?? 1,
            'tiempo_restante' => $borrador->getTiempoRestante(),
            'examen_semanal_id' => $semanal instanceof ExamenSemanal ? $semanal->getId() : null,
        ]);

        return $this->redirectToRoute('app_examen_psicotecnico_pregunta', [
            'numero' => max(1, (int) $borrador->getPreguntaActual()),
        ]);
    }

    #[Route('/psicotecnicos/test/borrador/{id}/eliminar', name: 'app_examen_psicotecnico_borrador_eliminar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function eliminarBorrador(int $id, Request $request): Response
    {
        $borrador = $this->borradorPropio($id);
        if (!$borrador instanceof ExamenBorrador) {
            $this->addFlash('error', 'Borrador no encontrado.');

            return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
        }
        if (!$this->isCsrfTokenValid('delete_borrador_psico_'.$id, $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

            return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
        }

        $this->entityManager->remove($borrador);
        $this->entityManager->flush();
        $this->addFlash('success', 'Borrador eliminado.');

        return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
    }

    #[Route('/psicotecnicos/test/pregunta/{numero}', name: 'app_examen_psicotecnico_pregunta', methods: ['GET', 'POST'], requirements: ['numero' => '\d+'])]
    public function pregunta(int $numero, Request $request, SessionInterface $session): Response
    {
        if ($respuesta = $this->soloAlumnos()) {
            return $respuesta;
        }
        $datos = $this->leerSesion($session);
        if ($datos === null) {
            $this->addFlash('error', 'No hay un test empezado. Puedes continuar uno guardado o empezar otro.');

            return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
        }

        $total = count($datos['ids']);
        $numero = min($total, max(1, $numero));
        $datos['pregunta_actual'] = $numero;
        $modoEstudio = !empty($datos['modo_estudio']);
        $ajax = $request->isXmlHttpRequest() || $request->headers->get('X-Requested-With') === 'XMLHttpRequest';

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('examen_psicotecnico_respuesta', $request->getPayload()->getString('_token'))) {
                if ($ajax) {
                    return $this->json(['success' => false, 'error' => 'La sesión del formulario ha caducado.'], 400);
                }
                $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

                return $this->redirectToRoute('app_examen_psicotecnico_pregunta', ['numero' => $numero]);
            }

            $accion = $request->getPayload()->getString('accion');
            if ($accion === 'anular') {
                if ($modoEstudio) {
                    return $ajax
                        ? $this->json(['success' => false, 'error' => 'En modo estudio la respuesta queda bloqueada.'], 403)
                        : $this->redirectToRoute('app_examen_psicotecnico_pregunta', ['numero' => $numero]);
                }
                $datos = $this->guardarRespuesta($datos, $numero, '');
                $session->set(self::SESION, $datos);

                return $ajax
                    ? $this->json(['success' => true])
                    : $this->redirectToRoute('app_examen_psicotecnico_pregunta', ['numero' => $numero]);
            }

            $datos = $this->guardarRespuesta($datos, $numero, $request->getPayload()->getString('respuesta'));
            if ($modoEstudio && $this->respuestaDe($datos, $numero) !== null) {
                $datos = $this->bloquear($datos, $numero);
            }
            $session->set(self::SESION, $datos);

            if ($ajax && $modoEstudio && $accion === '' && $this->respuestaDe($datos, $numero) !== null) {
                return $this->json($this->respuestaEstudio($datos, $numero));
            }

            if ($accion === 'guardar_borrador') {
                $tiempo = $request->getPayload()->get('tiempo_restante');
                $segundos = is_scalar($tiempo) && preg_match('/^\d+$/', (string) $tiempo) ? (int) $tiempo : null;
                $datos['borrador_id'] = $this->guardarBorrador($datos, $segundos);
                $session->remove(self::SESION);
                if ((int) ($datos['examen_semanal_id'] ?? 0) > 0) {
                    $this->addFlash('success', 'Examen guardado. Puedes continuarlo desde tus exámenes semanales.');

                    return $this->redirectToRoute('app_examen_semanal_alumno_index');
                }
                $this->addFlash('success', 'Test guardado. Puedes continuarlo desde esta página.');

                return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
            }

            if ($accion === 'finalizar') {
                return $this->finalizar($datos, $session);
            }

            $destino = $numero;
            $ir = $request->getPayload()->get('ir');
            if (is_scalar($ir) && preg_match('/^\d+$/', (string) $ir)) {
                $destino = (int) $ir;
            } elseif ($accion === 'anterior') {
                $destino = $numero - 1;
            } elseif ($accion === 'siguiente') {
                $destino = $numero + 1;
            }

            return $this->redirectToRoute('app_examen_psicotecnico_pregunta', [
                'numero' => min($total, max(1, $destino)),
            ]);
        }

        $tiempoRestante = $datos['tiempo_restante'] ?? null;
        unset($datos['tiempo_restante']);
        $session->set(self::SESION, $datos);

        $id = (int) $datos['ids'][$numero - 1];
        $ejercicio = $this->ejercicios->find($id);
        if (!$ejercicio instanceof EjercicioPsicotecnico) {
            $this->addFlash('error', 'No se encontró el ejercicio de esta pregunta.');

            return $this->redirectToRoute(
                (int) ($datos['examen_semanal_id'] ?? 0) > 0
                    ? 'app_examen_semanal_alumno_index'
                    : 'app_examen_psicotecnico_iniciar'
            );
        }
        $bloqueada = $this->estaBloqueada($datos, $id);
        $mapa = [];
        if ($modoEstudio) {
            foreach ($this->ejercicios->findByIds(array_map('intval', $datos['ids'])) as $item) {
                $mapa[(int) $item->getId()] = $item;
            }
        }

        $examenSemanal = null;
        $examenSemanalId = (int) ($datos['examen_semanal_id'] ?? 0);
        if ($examenSemanalId > 0) {
            $examenSemanal = $this->entityManager->find(ExamenSemanal::class, $examenSemanalId);
        }

        return $this->render('examen_psicotecnico/pregunta.html.twig', [
            'examenSemanal' => $examenSemanal,
            'numero' => $numero,
            'total' => $total,
            'ejercicio' => $ejercicio,
            'respuesta' => $this->respuestaDe($datos, $numero) ?? '',
            'minutos' => (int) ($datos['minutos'] ?? 60),
            'tiempoRestante' => is_int($tiempoRestante) ? $tiempoRestante : null,
            'borradorId' => (int) ($datos['borrador_id'] ?? 0),
            'dificultad' => (string) ($datos['dificultad_nombre'] ?? ''),
            'tipos' => $this->tipos->todos(),
            'estado' => $this->estado($datos, $numero, $mapa),
            'modoEstudio' => $modoEstudio,
            'preguntaBloqueada' => $bloqueada,
            'respuestaCorrecta' => $modoEstudio && $bloqueada && $ejercicio ? $ejercicio->getRespuestaCorrecta() : null,
            'solucion' => $modoEstudio && $bloqueada && $ejercicio ? $ejercicio->getSolucion() : null,
            'ids' => array_map('intval', $datos['ids']),
        ]);
    }

    #[Route('/psicotecnicos/test/historial', name: 'app_examen_psicotecnico_historial', methods: ['GET'])]
    public function historial(): Response
    {
        return $this->render('examen_psicotecnico/historial.html.twig', [
            'examenes' => $this->examenes->findByUsuario($this->usuario()),
            'tipos' => $this->tipos->todos(),
        ]);
    }

    #[Route('/psicotecnicos/test/resultado/{id}/eliminar', name: 'app_examen_psicotecnico_eliminar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function eliminar(ExamenPsicotecnico $examen, Request $request): Response
    {
        $this->comprobarAcceso($examen);
        if ($examen->getExamenSemanal() instanceof ExamenSemanal) {
            $this->addFlash('error', 'Este resultado pertenece a un examen semanal y no se puede borrar: si se borra, el examen volvería a estar disponible.');

            return $this->redirectToRoute('app_examen_psicotecnico_historial');
        }
        if (!$this->isCsrfTokenValid('delete_examen_psico_'.$examen->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

            return $this->redirectToRoute('app_examen_psicotecnico_historial');
        }

        $this->entityManager->remove($examen);
        $this->entityManager->flush();
        $this->addFlash('success', 'Test eliminado del historial.');

        return $this->redirectToRoute('app_examen_psicotecnico_historial');
    }

    #[Route('/psicotecnicos/test/resultado/{id}', name: 'app_examen_psicotecnico_resultado', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function resultado(ExamenPsicotecnico $examen): Response
    {
        $this->comprobarAcceso($examen);

        $ids = array_map('intval', $examen->getPreguntasIds());
        $mapa = [];
        foreach ($this->ejercicios->findByIds($ids) as $ejercicio) {
            $mapa[(int) $ejercicio->getId()] = $ejercicio;
        }

        $paraCorregir = [];
        foreach ($ids as $id) {
            if (!isset($mapa[$id])) {
                continue;
            }
            $paraCorregir[] = [
                'id' => $id,
                'correcta' => (string) $mapa[$id]->getRespuestaCorrecta(),
            ];
        }
        $detalle = [];
        foreach ($this->correccion->corregir($paraCorregir, $examen->getRespuestas())['detalle'] as $fila) {
            $detalle[$fila['id']] = $fila;
        }

        $preguntas = [];
        foreach ($ids as $id) {
            $fila = $detalle[$id] ?? null;
            $respuesta = $examen->getRespuestas()[(string) $id] ?? $examen->getRespuestas()[$id] ?? null;
            $preguntas[] = [
                'ejercicio' => $mapa[$id] ?? null,
                'respuestaAlumno' => $fila['respuesta'] ?? (is_string($respuesta) && $respuesta !== '' ? strtoupper($respuesta) : null),
                'esCorrecta' => $fila['esCorrecta'] ?? null,
            ];
        }

        return $this->render('examen_psicotecnico/resultado.html.twig', [
            'examen' => $examen,
            'preguntas' => $preguntas,
            'tipos' => $this->tipos->todos(),
            'nota' => (float) $examen->getNota(),
            'aciertos' => $examen->getAciertos(),
            'errores' => $examen->getErrores(),
            'enBlanco' => $examen->getEnBlanco(),
            'total' => $examen->getNumeroPreguntas(),
        ]);
    }

    /**
     * @param array<string, mixed> $datos
     */
    private function finalizar(array $datos, SessionInterface $session): Response
    {
        $ids = array_map('intval', $datos['ids']);
        $mapa = [];
        foreach ($this->ejercicios->findByIds($ids) as $ejercicio) {
            $mapa[(int) $ejercicio->getId()] = $ejercicio;
        }

        $paraCorregir = [];
        foreach ($ids as $id) {
            if (!isset($mapa[$id])) {
                continue;
            }
            $paraCorregir[] = [
                'id' => $id,
                'correcta' => (string) $mapa[$id]->getRespuestaCorrecta(),
            ];
        }

        $respuestas = is_array($datos['respuestas'] ?? null) ? $datos['respuestas'] : [];
        $resultado = $this->correccion->corregir($paraCorregir, $respuestas);
        $total = count($ids);
        $enBlanco = $resultado['enBlanco'] + ($total - count($paraCorregir));
        $nota = $this->calculoNota->notaPsicotecnico($resultado['aciertos'], $resultado['errores'], $total);
        $dificultad = $this->dificultades->find((int) ($datos['dificultad_id'] ?? 0));

        $examen = new ExamenPsicotecnico();
        $examen->setUsuario($this->usuario());
        if ($dificultad instanceof DificultadPsicotecnico) {
            $examen->setDificultad($dificultad);
        }
        $examen->setDificultadNombre((string) ($datos['dificultad_nombre'] ?? ''));
        $examen->setTipos(array_values(array_filter($datos['tipos'] ?? [], 'is_string')));
        $examen->setNumeroPreguntas($total);
        $examen->setFecha(new \DateTime());
        $examen->setNota(number_format($nota, 2, '.', ''));
        $examen->setAciertos($resultado['aciertos']);
        $examen->setErrores($resultado['errores']);
        $examen->setEnBlanco($enBlanco);
        $examen->setRespuestas($respuestas);
        $examen->setPreguntasIds($ids);
        $semanalId = (int) ($datos['examen_semanal_id'] ?? 0);
        if ($semanalId > 0) {
            $semanal = $this->entityManager->find(ExamenSemanal::class, $semanalId);
            if ($semanal instanceof ExamenSemanal) {
                $yaHecho = $this->examenes->findOneBy(['usuario' => $this->usuario(), 'examenSemanal' => $semanal]);
                if ($yaHecho instanceof ExamenPsicotecnico) {
                    $this->eliminarBorradorDe($datos);
                    $this->entityManager->flush();
                    $session->remove(self::SESION);
                    $this->addFlash('error', 'Ya has realizado este examen semanal.');

                    return $this->redirectToRoute('app_examen_psicotecnico_resultado', ['id' => $yaHecho->getId()]);
                }
                $examen->setExamenSemanal($semanal);
            }
        }

        $this->entityManager->persist($examen);
        $this->eliminarBorradorDe($datos);
        $this->entityManager->flush();
        $session->remove(self::SESION);

        return $this->redirectToRoute('app_examen_psicotecnico_resultado', ['id' => $examen->getId()]);
    }

    /**
     * @param list<DificultadPsicotecnico> $activas
     *
     * @return array<int, array<string, int>>
     */
    private function conteos(array $activas): array
    {
        $mapa = [];
        foreach ($activas as $dificultad) {
            $mapa[(int) $dificultad->getId()] = [];
            foreach (array_keys($this->tipos->todos()) as $clave) {
                $mapa[(int) $dificultad->getId()][$clave] = 0;
            }
        }
        foreach ($this->ejercicios->contarAgrupado() as $fila) {
            $id = (int) $fila['dificultadId'];
            $tipo = (string) $fila['tipo'];
            if (isset($mapa[$id][$tipo])) {
                $mapa[$id][$tipo] = (int) $fila['total'];
            }
        }

        return $mapa;
    }

    /**
     * @param mixed $pedidos
     *
     * @return list<string>
     */
    private function normalizarTipos(mixed $pedidos): array
    {
        if (!is_array($pedidos)) {
            return [];
        }

        $marcados = [];
        foreach ($pedidos as $tipo) {
            if (is_string($tipo) && $this->tipos->es($tipo)) {
                $marcados[$tipo] = true;
            }
        }

        $seleccion = [];
        foreach (array_keys($this->tipos->todos()) as $clave) {
            if (isset($marcados[$clave])) {
                $seleccion[] = $clave;
            }
        }

        return $seleccion;
    }

    /**
     * @param list<string> $seleccion
     */
    private function validarInicio(array $seleccion, mixed $dificultad, int $numero, int $minutos): ?string
    {
        if ($seleccion === []) {
            return 'Selecciona al menos un tipo de ejercicio.';
        }
        if (!$dificultad instanceof DificultadPsicotecnico || !$dificultad->isActivo()) {
            return 'Elige un nivel de dificultad activo.';
        }
        if (!in_array($numero, self::NUMEROS, true)) {
            return 'Elige un número de ejercicios de la lista.';
        }
        if (!in_array($minutos, self::TIEMPOS, true)) {
            return 'Elige un tiempo de la lista.';
        }

        return null;
    }

    /**
     * @param list<string> $seleccion
     *
     * @return array<string, list<int>>
     */
    private function bolsas(array $seleccion, int $dificultadId, bool $soloFalladas): array
    {
        $bolsas = $this->ejercicios->idsActivosPorTipo($seleccion, $dificultadId);
        if (!$soloFalladas) {
            return $bolsas;
        }

        $fallados = array_flip($this->examenes->idsFallados($this->usuario()));
        foreach ($bolsas as $tipo => $ids) {
            $bolsas[$tipo] = array_values(array_filter(
                $ids,
                static fn (int $id): bool => isset($fallados[$id])
            ));
        }

        return $bolsas;
    }

    /**
     * @return list<ExamenBorrador>
     */
    private function borradores(): array
    {
        return $this->entityManager->getRepository(ExamenBorrador::class)->createQueryBuilder('b')
            ->andWhere('b.usuario = :usuario')
            ->andWhere('b.tipoExamen = :tipo')
            ->andWhere('b.examenSemanal IS NULL')
            ->setParameter('usuario', $this->usuario())
            ->setParameter('tipo', self::TIPO_BORRADOR)
            ->orderBy('b.fechaActualizacion', 'DESC')
            ->getQuery()
            ->getResult();
    }

    private function borradorPropio(int $id): ?ExamenBorrador
    {
        $borrador = $this->entityManager->find(ExamenBorrador::class, $id);
        if (!$borrador instanceof ExamenBorrador || $borrador->getTipoExamen() !== self::TIPO_BORRADOR) {
            return null;
        }
        $dueno = $borrador->getUsuario();
        if ($dueno === null || $dueno->getId() !== $this->usuario()->getId()) {
            return null;
        }

        return $borrador;
    }

    /**
     * @param array<string, mixed> $datos
     */
    private function guardarBorrador(array $datos, ?int $tiempoRestante): int
    {
        $borrador = null;
        $id = (int) ($datos['borrador_id'] ?? 0);
        if ($id > 0) {
            $borrador = $this->borradorPropio($id);
        }
        if (!$borrador instanceof ExamenBorrador) {
            $borrador = new ExamenBorrador();
            $borrador->setUsuario($this->usuario());
            $borrador->setTipoExamen(self::TIPO_BORRADOR);
        }

        $borrador->setConfig([
            'dificultad_id' => $datos['dificultad_id'] ?? null,
            'dificultad_nombre' => (string) ($datos['dificultad_nombre'] ?? ''),
            'tipos' => array_values(array_filter($datos['tipos'] ?? [], 'is_string')),
            'minutos' => (int) ($datos['minutos'] ?? 60),
            'modo_estudio' => !empty($datos['modo_estudio']),
            'solo_falladas' => !empty($datos['solo_falladas']),
            'bloqueadas' => array_values(array_map('intval', is_array($datos['bloqueadas'] ?? null) ? $datos['bloqueadas'] : [])),
        ]);
        $semanalId = (int) ($datos['examen_semanal_id'] ?? 0);
        if ($semanalId > 0) {
            $semanal = $this->entityManager->find(ExamenSemanal::class, $semanalId);
            if ($semanal instanceof ExamenSemanal) {
                $borrador->setExamenSemanal($semanal);
            }
        }
        $borrador->setPreguntasIds(array_map('intval', is_array($datos['ids'] ?? null) ? $datos['ids'] : []));
        $borrador->setRespuestas(is_array($datos['respuestas'] ?? null) ? $datos['respuestas'] : []);
        $borrador->setPreguntaActual(max(1, (int) ($datos['pregunta_actual'] ?? 1)));
        $borrador->setTiempoRestante($tiempoRestante);
        $borrador->setFechaActualizacion(new \DateTime());
        $this->entityManager->persist($borrador);
        $this->entityManager->flush();

        return (int) $borrador->getId();
    }

    /**
     * @param array<string, mixed> $datos
     */
    private function eliminarBorradorDe(array $datos): void
    {
        $id = (int) ($datos['borrador_id'] ?? 0);
        if ($id < 1) {
            return;
        }
        $borrador = $this->borradorPropio($id);
        if ($borrador instanceof ExamenBorrador) {
            $this->entityManager->remove($borrador);
        }
    }

    /**
     * @param array<string, mixed> $datos
     *
     * @return array<string, mixed>
     */
    private function respuestaEstudio(array $datos, int $numero): array
    {
        $id = (int) ($datos['ids'][$numero - 1] ?? 0);
        $ejercicio = $this->ejercicios->find($id);
        $respuesta = $this->respuestaDe($datos, $numero);
        $correcta = strtoupper(trim((string) $ejercicio?->getRespuestaCorrecta()));
        $mapa = [];
        foreach ($this->ejercicios->findByIds(array_map('intval', $datos['ids'])) as $item) {
            $mapa[(int) $item->getId()] = $item;
        }

        return [
            'success' => true,
            'respuestaCorrecta' => $correcta,
            'respuestaAlumno' => $respuesta,
            'esCorrecta' => $respuesta !== null && $respuesta === $correcta,
            'solucion' => (string) $ejercicio?->getSolucion(),
            'estado' => $this->estado($datos, $numero, $mapa),
        ];
    }

    /**
     * @param array<string, mixed> $datos
     */
    private function respuestaDe(array $datos, int $numero): ?string
    {
        $id = $datos['ids'][$numero - 1] ?? null;
        if ($id === null) {
            return null;
        }
        $respuesta = $datos['respuestas'][(string) $id] ?? $datos['respuestas'][(int) $id] ?? null;

        return is_string($respuesta) && $respuesta !== '' ? $respuesta : null;
    }

    /**
     * @param array<string, mixed> $datos
     */
    private function estaBloqueada(array $datos, int $id): bool
    {
        $bloqueadas = is_array($datos['bloqueadas'] ?? null) ? $datos['bloqueadas'] : [];

        return in_array($id, array_map('intval', $bloqueadas), true);
    }

    /**
     * @param array<string, mixed> $datos
     *
     * @return array<string, mixed>
     */
    private function bloquear(array $datos, int $numero): array
    {
        $id = (int) ($datos['ids'][$numero - 1] ?? 0);
        if ($id < 1 || $this->estaBloqueada($datos, $id)) {
            return $datos;
        }
        $bloqueadas = is_array($datos['bloqueadas'] ?? null) ? $datos['bloqueadas'] : [];
        $bloqueadas[] = $id;
        $datos['bloqueadas'] = array_values(array_unique(array_map('intval', $bloqueadas)));

        return $datos;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function leerSesion(SessionInterface $session): ?array
    {
        $datos = $session->get(self::SESION);
        if (!is_array($datos) || !isset($datos['ids']) || !is_array($datos['ids']) || $datos['ids'] === []) {
            return null;
        }
        if (!isset($datos['respuestas']) || !is_array($datos['respuestas'])) {
            $datos['respuestas'] = [];
        }

        return $datos;
    }

    /**
     * @param array<string, mixed> $datos
     *
     * @return array<string, mixed>
     */
    private function guardarRespuesta(array $datos, int $numero, string $respuesta): array
    {
        $id = $datos['ids'][$numero - 1] ?? null;
        if ($id === null) {
            return $datos;
        }

        if ($this->estaBloqueada($datos, (int) $id)) {
            return $datos;
        }

        $respuesta = strtoupper(trim($respuesta));
        $clave = (string) $id;
        if (!in_array($respuesta, ['A', 'B', 'C', 'D'], true)) {
            unset($datos['respuestas'][$clave]);
        } else {
            $datos['respuestas'][$clave] = $respuesta;
        }

        return $datos;
    }

    /**
     * @param array<string, mixed> $datos
     *
     * @param array<int, \App\Entity\EjercicioPsicotecnico> $mapa
     *
     * @return array<int, array{esActual: bool, tieneRespuesta: bool, esCorrecta: ?bool}>
     */
    private function estado(array $datos, int $actual, array $mapa = []): array
    {
        $estado = [];
        $respuestas = is_array($datos['respuestas'] ?? null) ? $datos['respuestas'] : [];
        $modo = !empty($datos['modo_estudio']);
        foreach ($datos['ids'] as $indice => $id) {
            $numero = $indice + 1;
            $respuesta = $respuestas[(string) $id] ?? $respuestas[(int) $id] ?? null;
            $tiene = is_string($respuesta) && $respuesta !== '';
            $esCorrecta = null;
            if ($modo && $tiene && isset($mapa[(int) $id])) {
                $esCorrecta = strtoupper($respuesta) === strtoupper(trim((string) $mapa[(int) $id]->getRespuestaCorrecta()));
            }
            $estado[$numero] = [
                'esActual' => $numero === $actual,
                'tieneRespuesta' => $tiene,
                'esCorrecta' => $esCorrecta,
            ];
        }

        return $estado;
    }

    private function soloAlumnos(): ?Response
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            return null;
        }

        $this->addFlash('info', 'Los tests psicotécnicos los realizan los alumnos. Desde aquí se gestiona el banco.');

        return $this->redirectToRoute('app_ejercicio_psicotecnico_index');
    }

    private function comprobarAcceso(ExamenPsicotecnico $examen): void
    {
        $dueno = $examen->getUsuario();
        $actual = $this->getUser();
        $esPropio = $dueno !== null && $actual instanceof User && $dueno->getId() === $actual->getId();
        if (!$esPropio && !$this->isGranted('ROLE_PROFESOR')) {
            throw $this->createAccessDeniedException();
        }
    }

    private function usuario(): User
    {
        $usuario = $this->getUser();
        if (!$usuario instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $usuario;
    }
}
