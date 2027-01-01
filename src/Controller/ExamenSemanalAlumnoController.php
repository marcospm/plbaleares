<?php

namespace App\Controller;

use App\Entity\Examen;
use App\Entity\ExamenPsicotecnico;
use App\Entity\ExamenSemanal;
use App\Entity\RealizacionExamenSemanal;
use App\Entity\User;
use App\Repository\ExamenSemanalRepository;
use App\Repository\ExamenRepository;
use App\Repository\ExamenBorradorRepository;
use App\Repository\RealizacionExamenSemanalRepository;
use App\Repository\TemaRepository;
use App\Repository\TemaMunicipalRepository;
use App\Repository\MunicipioRepository;
use App\Entity\ExamenBorrador;
use App\Form\ExamenSemanalPDFType;
use App\Service\CalculoNota;
use App\Service\ExamenSemanalImpresion;
use App\Service\ExamenSemanalPdf;
use App\Service\NotificacionService;
use App\Service\ExamenSemanalPreguntasService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/examen-semanal-alumno')]
#[IsGranted('ROLE_USER')]
class ExamenSemanalAlumnoController extends AbstractController
{
    public function __construct(
        private ExamenSemanalRepository $examenSemanalRepository,
        private ExamenRepository $examenRepository,
        private ExamenBorradorRepository $examenBorradorRepository,
        private TemaRepository $temaRepository,
        private TemaMunicipalRepository $temaMunicipalRepository,
        private MunicipioRepository $municipioRepository,
        private ExamenSemanalPreguntasService $examenSemanalPreguntas,
        private EntityManagerInterface $entityManager,
        private NotificacionService $notificacionService,
        private ?CacheItemPoolInterface $cache = null
    ) {
    }

    #[Route('/', name: 'app_examen_semanal_alumno_index', methods: ['GET'])]
    public function index(Request $request, CalculoNota $calculoNota, RealizacionExamenSemanalRepository $realizacionSemanalRepository): Response
    {
        // Verificar que no sea profesor ni admin
        if ($this->isGranted('ROLE_PROFESOR') || $this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('Esta ruta es solo para alumnos.');
        }

        $alumno = $this->getUser();

        // Obtener grupos del alumno
        $gruposAlumno = $alumno->getGrupos();
        $gruposIds = array_map(fn($g) => $g->getId(), $gruposAlumno->toArray());

        // Obtener versión del caché de exámenes semanales
        $version = 0;
        if ($this->cache) {
            $versionItem = $this->cache->getItem('examenes_semanales_version');
            if ($versionItem->isHit()) {
                $version = $versionItem->get();
            }
        }

        // Generar clave de caché única para este alumno y sus grupos (incluyendo versión).
        // Se guardan solo los ids: cachear las entidades perdía alumno y grupo.
        $gruposIdsSorted = $gruposIds;
        sort($gruposIdsSorted);
        $cacheKey = 'examenes_semanales_alumno_' . $alumno->getId() . '_grupos_' . md5(implode(',', $gruposIdsSorted)) . '_v' . $version . '_lista';

        $idsCache = null;
        $item = null;
        if ($this->cache) {
            $item = $this->cache->getItem($cacheKey);
            if ($item->isHit() && is_array($item->get())) {
                $idsCache = $item->get();
            }
        }

        $conAudiencia = static function (QueryBuilder $qb): QueryBuilder {
            return $qb
                ->leftJoin('e.alumno', 'alumno')->addSelect('alumno')
                ->leftJoin('e.grupo', 'grupo')->addSelect('grupo');
        };

        if (is_array($idsCache)) {
            $todosExamenes = $idsCache === [] ? [] : $conAudiencia($this->examenSemanalRepository->createQueryBuilder('e'))
                ->where('e.id IN (:ids)')
                ->setParameter('ids', $idsCache)
                ->orderBy('e.fechaApertura', 'DESC')
                ->getQuery()
                ->getResult();
        } else {
            // Sin audiencia: todos. Con grupo: el grupo. Con alumno: solo esa persona.
            $qb = $conAudiencia($this->examenSemanalRepository->createQueryBuilder('e'))
                ->where('e.activo = :activo')
                ->andWhere('e.borrador = :borrador')
                ->andWhere('(e.alumno = :alumnoId) OR (e.alumno IS NULL AND (e.grupo IS NULL OR e.grupo IN (:gruposIds)))')
                ->setParameter('activo', true)
                ->setParameter('borrador', false)
                ->setParameter('alumnoId', $alumno->getId())
                ->setParameter('gruposIds', !empty($gruposIds) ? $gruposIds : [-1])
                ->orderBy('e.fechaApertura', 'DESC');

            $todosExamenes = $qb->getQuery()->getResult();

            if ($this->cache && $item) {
                $item->set(array_values(array_map(static fn (ExamenSemanal $examen): int => (int) $examen->getId(), $todosExamenes)));
                $item->expiresAfter(300);
                $this->cache->save($item);
            }
        }

        $examenesActuales = [];
        $examenesPasados = [];
        foreach ($todosExamenes as $examen) {
            if ($examen->isBorrador()) {
                continue;
            }
            if ($examen->estaCerrado()) {
                $examenesPasados[] = $examen;
            } else {
                $examenesActuales[] = $examen;
            }
        }
        usort($examenesActuales, static function (ExamenSemanal $a, ExamenSemanal $b): int {
            $tipo = static function (ExamenSemanal $examen): int {
                if ($examen->isPsicotecnico()) {
                    return 3;
                }
                if ($examen->getConvocatoria() !== null) {
                    return 2;
                }
                if ($examen->getMunicipio() !== null) {
                    return 1;
                }

                return 0;
            };
            $orden = $tipo($a) <=> $tipo($b);

            return $orden !== 0 ? $orden : $b->getFechaApertura() <=> $a->getFechaApertura();
        });
        usort($examenesPasados, fn (ExamenSemanal $a, ExamenSemanal $b) => $b->getFechaCierre() <=> $a->getFechaCierre());

        $realizadosSemanal = $realizacionSemanalRepository->idsPorUsuario((int) $alumno->getId());
        $busquedaPasados = trim($request->query->getString('q'));
        $estadoPasados = $request->query->getString('estado');
        if (!in_array($estadoPasados, ['pendiente', 'realizado'], true)) {
            $estadoPasados = '';
        }
        $hayPasados = $examenesPasados !== [];
        if ($busquedaPasados !== '') {
            $buscado = mb_strtolower($busquedaPasados);
            $examenesPasados = array_values(array_filter(
                $examenesPasados,
                static fn (ExamenSemanal $examen): bool => str_contains(mb_strtolower((string) $examen->getNombre()), $buscado)
            ));
        }
        if ($estadoPasados !== '') {
            $soloRealizados = $estadoPasados === 'realizado';
            $examenesPasados = array_values(array_filter(
                $examenesPasados,
                static fn (ExamenSemanal $examen): bool => isset($realizadosSemanal[(int) $examen->getId()]) === $soloRealizados
            ));
        }

        $porPagina = 10;
        $totalPasados = count($examenesPasados);
        $totalPaginasPasados = max(1, (int) ceil($totalPasados / $porPagina));
        $paginaPasados = min($totalPaginasPasados, max(1, $request->query->getInt('page', 1)));
        $examenesPasados = array_slice($examenesPasados, ($paginaPasados - 1) * $porPagina, $porPagina);

        $notasSemanal = [];
        $examenesCompletados = $this->examenRepository->createQueryBuilder('e')
            ->where('e.usuario = :usuario')
            ->andWhere('e.examenSemanal IS NOT NULL')
            ->setParameter('usuario', $alumno)
            ->getQuery()
            ->getResult();
        foreach ($examenesCompletados as $examen) {
            $semanal = $examen->getExamenSemanal();
            if ($semanal === null || $semanal->getId() === null || $examen->getId() === null) {
                continue;
            }
            $notasSemanal[$semanal->getId()] = [
                'nota' => $examen->getNota(),
                'aciertos' => $examen->getAciertos(),
                'errores' => $examen->getErrores(),
                'pdf' => $examen->isRealizadoEnPDF(),
                'detalle' => $this->generateUrl('app_examen_detalle', ['id' => $examen->getId()]),
                'ranking' => $this->generateUrl('app_examen_semanal_alumno_ranking', ['id' => $semanal->getId()]),
            ];
        }

        $psicotecnicosHechos = $this->entityManager->getRepository(ExamenPsicotecnico::class)->createQueryBuilder('e')
            ->where('e.usuario = :usuario')
            ->andWhere('e.examenSemanal IS NOT NULL')
            ->setParameter('usuario', $alumno)
            ->getQuery()
            ->getResult();
        foreach ($psicotecnicosHechos as $psico) {
            $semanal = $psico->getExamenSemanal();
            if ($semanal === null || $semanal->getId() === null || $psico->getId() === null) {
                continue;
            }
            $origenPdf = ($psico->getRespuestas()['_origen'] ?? null) === 'pdf';
            $notasSemanal[$semanal->getId()] = [
                'nota' => $psico->getNota(),
                'aciertos' => $psico->getAciertos(),
                'errores' => $psico->getErrores(),
                'pdf' => $origenPdf,
                'detalle' => $this->generateUrl('app_examen_psicotecnico_resultado', ['id' => $psico->getId()]),
                'ranking' => $this->generateUrl('app_examen_semanal_alumno_ranking', ['id' => $semanal->getId()]),
            ];
        }

        // Obtener todos los borradores del alumno para los exámenes que sigue pudiendo hacer
        $borradoresSemanales = [];
        $examenesIds = array_map(fn($e) => $e->getId(), $examenesActuales);
        if (!empty($examenesIds)) {
            $borradores = $this->examenBorradorRepository->createQueryBuilder('b')
                ->where('b.usuario = :usuario')
                ->andWhere('b.examenSemanal IN (:examenesIds)')
                ->setParameter('usuario', $alumno)
                ->setParameter('examenesIds', $examenesIds)
                ->getQuery()
                ->getResult();
            
            foreach ($borradores as $borrador) {
                if ($borrador->getExamenSemanal()) {
                    $borradoresSemanales[$borrador->getExamenSemanal()->getId()] = [
                        'preguntaActual' => $borrador->getPreguntaActual(),
                        'preguntasIds' => $borrador->getPreguntasIds(),
                        'respuestas' => $borrador->getRespuestas(),
                        'tiempoRestante' => $borrador->getTiempoRestante(),
                    ];
                }
            }
        }

        usort($examenesCompletados, static fn (Examen $a, Examen $b) => $b->getFecha() <=> $a->getFecha());

        return $this->render('examen_semanal_alumno/index.html.twig', [
            'examenesActuales' => $examenesActuales,
            'examenesPasados' => $examenesPasados,
            'paginaPasados' => $paginaPasados,
            'totalPaginasPasados' => $totalPaginasPasados,
            'totalPasados' => $totalPasados,
            'hayPasados' => $hayPasados,
            'busquedaPasados' => $busquedaPasados,
            'estadoPasados' => $estadoPasados,
            'notasSemanal' => $notasSemanal,
            'examenesRealizados' => $examenesCompletados,
            'borradoresSemanales' => $borradoresSemanales,
            'fallosExamen' => $calculoNota->fallosExamen(),
            'fallosPsicotecnico' => $calculoNota->fallosPsicotecnico(),
            'realizadosSemanal' => $realizadosSemanal,
        ]);
    }

    #[Route('/{id}/realizado', name: 'app_examen_semanal_alumno_realizado', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function realizado(
        Request $request,
        ExamenSemanal $examenSemanal,
        RealizacionExamenSemanalRepository $realizacionRepository,
    ): Response {
        $this->exigirAlumnoDelExamen($examenSemanal);
        $volver = $this->redirect($this->generateUrl('app_examen_semanal_alumno_index', $this->filtrosPasados($request)).'#pasados');
        if (!$examenSemanal->estaCerrado()) {
            $this->addFlash('error', 'Solo puedes marcar los exámenes que ya han pasado.');

            return $volver;
        }
        if (!$this->isCsrfTokenValid('realizar_examen_semanal'.$examenSemanal->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'No se pudo guardar el cambio. Vuelve a intentarlo.');

            return $volver;
        }

        $usuario = $this->getUser();
        if (!$usuario instanceof User) {
            throw $this->createAccessDeniedException('Esta ruta es solo para alumnos.');
        }
        $realizacion = $realizacionRepository->findOneBy([
            'usuario' => $usuario,
            'examen' => $examenSemanal,
        ]);
        if ($realizacion instanceof RealizacionExamenSemanal) {
            $this->entityManager->remove($realizacion);
            $this->addFlash('success', 'El examen vuelve a estar pendiente.');
        } else {
            $realizacion = new RealizacionExamenSemanal();
            $realizacion->setExamen($examenSemanal);
            $realizacion->setUsuario($usuario);
            $this->entityManager->persist($realizacion);
            $this->addFlash('success', 'Examen marcado como realizado.');
        }
        $this->entityManager->flush();

        return $volver;
    }

    /**
     * @return array<string, int|string>
     */
    private function filtrosPasados(Request $request): array
    {
        $params = [];
        $busqueda = trim($request->getPayload()->getString('q'));
        if ($busqueda !== '') {
            $params['q'] = $busqueda;
        }
        $estado = $request->getPayload()->getString('estado');
        if ($estado === 'pendiente' || $estado === 'realizado') {
            $params['estado'] = $estado;
        }
        $pagina = $request->getPayload()->getInt('page');
        if ($pagina > 1) {
            $params['page'] = $pagina;
        }

        return $params;
    }

    #[Route('/{id}/pdf', name: 'app_examen_semanal_alumno_pdf', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function pdf(ExamenSemanal $examenSemanal, ExamenSemanalImpresion $impresion, ExamenSemanalPdf $pdf): Response
    {
        $this->exigirAlumnoDelExamen($examenSemanal);
        if ($examenSemanal->estaPendiente()) {
            $this->addFlash('error', 'Este examen todavía no está abierto.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        return $this->descargarPdf($examenSemanal, false, $impresion, $pdf);
    }

    #[Route('/{id}/respuestas', name: 'app_examen_semanal_alumno_respuestas', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function respuestas(ExamenSemanal $examenSemanal, ExamenSemanalImpresion $impresion, ExamenSemanalPdf $pdf): Response
    {
        $this->exigirAlumnoDelExamen($examenSemanal);
        if (!$examenSemanal->estaCerrado()) {
            $this->addFlash('error', 'Las soluciones se pueden ver cuando el examen ya ha cerrado.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        return $this->descargarPdf($examenSemanal, true, $impresion, $pdf);
    }

    #[Route('/{id}/realizar', name: 'app_examen_semanal_alumno_realizar', methods: ['GET', 'POST'])]
    public function realizar(Request $request, ExamenSemanal $examenSemanal, SessionInterface $session): Response
    {
        // Verificar que no sea profesor ni admin
        if ($this->isGranted('ROLE_PROFESOR') || $this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('Esta ruta es solo para alumnos.');
        }

        $alumno = $this->getUser();
        if (!$alumno instanceof User || !$examenSemanal->visiblePara($alumno)) {
            throw $this->createAccessDeniedException('Este examen no está asignado a tu usuario.');
        }

        if ($examenSemanal->isPsicotecnico()) {
            return $this->redirectToRoute('app_examen_psicotecnico_semanal', ['id' => $examenSemanal->getId()]);
        }

        // Verificar que el examen esté disponible
        if (!$examenSemanal->estaDisponible()) {
            $this->addFlash('error', 'Este examen no está disponible en este momento.');
            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        // Verificar que el alumno no haya realizado ya este examen
        $examenRealizado = $this->examenRepository->createQueryBuilder('e')
            ->where('e.usuario = :usuario')
            ->andWhere('e.examenSemanal = :examenSemanal')
            ->setParameter('usuario', $alumno)
            ->setParameter('examenSemanal', $examenSemanal)
            ->getQuery()
            ->getOneOrNullResult();
        
        if ($examenRealizado) {
            // Si ya tiene un examen realizado en PDF, no puede hacer el online
            if ($examenRealizado->isRealizadoEnPDF()) {
                $this->addFlash('error', 'Ya has realizado este examen en formato PDF. Puedes editar los resultados desde la lista de exámenes realizados.');
                return $this->redirectToRoute('app_examen_semanal_alumno_index');
            }
            // Si ya tiene un examen online, no puede hacerlo de nuevo
            $this->addFlash('error', 'Ya has realizado este examen semanal.');
            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        // Verificar si hay un borrador para este examen semanal
        $borrador = $this->examenBorradorRepository->findOneByUsuarioAndExamenSemanal($alumno, $examenSemanal);
        
        // Si hay borrador, restaurar desde él
        if ($borrador) {
            $session->set('examen_preguntas', $borrador->getPreguntasIds());
            $session->set('examen_respuestas', $borrador->getRespuestas());
            $session->set('examen_config', $borrador->getConfig());
            $session->set('examen_pregunta_actual', $borrador->getPreguntaActual());
            $session->set('examen_tiempo_restante', $borrador->getTiempoRestante());
            
            return $this->redirectToRoute('app_examen_pregunta', ['numero' => $borrador->getPreguntaActual()]);
        }
        
        // Limpiar sesión de examen anterior si existe
        $session->remove('examen_preguntas');
        $session->remove('examen_respuestas');
        $session->remove('examen_config');
        $session->remove('examen_pregunta_actual');

        $esMunicipal = $examenSemanal->getMunicipio() !== null;
        $esConvocatoria = $examenSemanal->getConvocatoria() !== null;

        if ($examenSemanal->getModoCreacion() !== 'preguntas_especificas') {
            if (($esMunicipal || $esConvocatoria) && $examenSemanal->getTemasMunicipales()->isEmpty()) {
                $this->addFlash('error', 'Este examen semanal no tiene temas municipales asignados. Contacta con tu profesor.');
                return $this->redirectToRoute('app_examen_semanal_alumno_index');
            }
            if (!$esMunicipal && !$esConvocatoria && $examenSemanal->getTemas()->isEmpty()) {
                $this->addFlash('error', 'Este examen semanal no tiene temas asignados. Contacta con tu profesor.');
                return $this->redirectToRoute('app_examen_semanal_alumno_index');
            }
        }

        $preguntas = $this->examenSemanalPreguntas->cargar($examenSemanal);

        if (empty($preguntas)) {
            $mensajeError = 'No hay preguntas disponibles para este examen.';
            if ($examenSemanal->getModoCreacion() === 'preguntas_especificas') {
                $mensajeError .= ' El examen no tiene preguntas específicas asignadas o todas están desactivadas.';
            } else {
                $mensajeError .= ' No hay preguntas activas para los temas y dificultad configurados en este examen.';
            }
            $this->addFlash('error', $mensajeError);
            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        $numeroPreguntas = $examenSemanal->getNumeroPreguntas();
        $preguntas = $this->examenSemanalPreguntas->ordenar($examenSemanal, $preguntas);

        if ($numeroPreguntas !== null && $numeroPreguntas > 0 && count($preguntas) < $numeroPreguntas) {
            $this->addFlash('info', 'Solo hay ' . count($preguntas) . ' preguntas disponibles sin repetir artículos. El examen se realizará con todas las preguntas disponibles.');
        }
        
        // Verificar nuevamente que haya preguntas después de la selección
        if (empty($preguntas)) {
            $this->addFlash('error', 'No se pudieron seleccionar preguntas para este examen. Puede que todas las preguntas disponibles compartan el mismo artículo y no se puedan usar juntas.');
            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        $preguntasIds = array_map(fn($p) => $p->getId(), $preguntas);

        // Guardar en sesión
        $config = [
            'dificultad' => $examenSemanal->getDificultad(),
            'numero_preguntas' => count($preguntasIds),
            'es_municipal' => $esMunicipal || $esConvocatoria,
            'examen_semanal_id' => $examenSemanal->getId(),
        ];
        
        if ($esConvocatoria) {
            // Examen de convocatoria
            $config['convocatoria_id'] = $examenSemanal->getConvocatoria()->getId();
            $config['municipio_id'] = null; // No hay un municipio específico
            
            // Si el examen está en modo preguntas específicas, extraer temas municipales de las preguntas
            if ($examenSemanal->getModoCreacion() === 'preguntas_especificas') {
                $temasMunicipalesIds = [];
                foreach ($preguntas as $pregunta) {
                    if (method_exists($pregunta, 'getTemaMunicipal') && $pregunta->getTemaMunicipal()) {
                        $temaId = $pregunta->getTemaMunicipal()->getId();
                        if (!in_array($temaId, $temasMunicipalesIds)) {
                            $temasMunicipalesIds[] = $temaId;
                        }
                    }
                }
                $config['temas_municipales'] = $temasMunicipalesIds;
            } else {
                // Modo tradicional: usar los temas municipales del examen semanal
                $config['temas_municipales'] = array_map(fn($t) => $t->getId(), $examenSemanal->getTemasMunicipales()->toArray());
            }
        } elseif ($esMunicipal) {
            // Examen municipal
            $config['municipio_id'] = $examenSemanal->getMunicipio()->getId();
            
            // Si el examen está en modo preguntas específicas, extraer temas municipales de las preguntas
            if ($examenSemanal->getModoCreacion() === 'preguntas_especificas') {
                $temasMunicipalesIds = [];
                foreach ($preguntas as $pregunta) {
                    if (method_exists($pregunta, 'getTemaMunicipal') && $pregunta->getTemaMunicipal()) {
                        $temaId = $pregunta->getTemaMunicipal()->getId();
                        if (!in_array($temaId, $temasMunicipalesIds)) {
                            $temasMunicipalesIds[] = $temaId;
                        }
                    }
                }
                $config['temas_municipales'] = $temasMunicipalesIds;
            } else {
                // Modo tradicional: usar los temas municipales del examen semanal
                $config['temas_municipales'] = array_map(fn($t) => $t->getId(), $examenSemanal->getTemasMunicipales()->toArray());
            }
        } else {
            // Examen general
            $config['temas'] = array_map(fn($t) => $t->getId(), $examenSemanal->getTemas()->toArray());
        }
        
        $session->set('examen_preguntas', $preguntasIds);
        $session->set('examen_respuestas', []);
        $session->set('examen_config', $config);
        $session->set('examen_pregunta_actual', 0);

        // Guardar automáticamente en borrador al iniciar el examen semanal
        // Permite múltiples borradores - no se eliminan los anteriores
        $borrador = new ExamenBorrador();
        // Asegurar que el alumno esté gestionado por el EntityManager
        if (!$this->entityManager->contains($alumno)) {
            $alumno = $this->entityManager->getReference(User::class, $alumno->getId());
        }
        $borrador->setUsuario($alumno);
        $borrador->setTipoExamen('semanal');
        $borrador->setExamenSemanal($examenSemanal);
        $borrador->setConfig($config);
        $borrador->setPreguntasIds($preguntasIds);
        $borrador->setRespuestas([]);
        $borrador->setPreguntaActual(0);
        $borrador->setTiempoRestante(null);
        $borrador->setFechaActualizacion(new \DateTime());
        
        $this->entityManager->persist($borrador);
        $this->entityManager->flush();

        return $this->redirectToRoute('app_examen_pregunta', ['numero' => 1]);
    }

    #[Route('/{id}/ranking', name: 'app_examen_semanal_alumno_ranking', methods: ['GET'])]
    public function ranking(ExamenSemanal $examenSemanal): Response
    {
        // Verificar que no sea profesor ni admin
        if ($this->isGranted('ROLE_PROFESOR') || $this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('Esta ruta es solo para alumnos.');
        }

        $examenes = $this->examenRepository->createQueryBuilder('e')
            ->where('e.examenSemanal = :examenSemanal')
            ->setParameter('examenSemanal', $examenSemanal)
            ->getQuery()
            ->getResult();
        $psicotecnicos = $this->entityManager->getRepository(ExamenPsicotecnico::class)->createQueryBuilder('p')
            ->join('p.usuario', 'u')->addSelect('u')
            ->where('p.examenSemanal = :examenSemanal')
            ->setParameter('examenSemanal', $examenSemanal)
            ->getQuery()
            ->getResult();
        $examenes = array_merge($examenes, $psicotecnicos);
        usort($examenes, static function (Examen|ExamenPsicotecnico $a, Examen|ExamenPsicotecnico $b): int {
            $porNota = (float) $b->getNota() <=> (float) $a->getNota();
            if ($porNota !== 0) {
                return $porNota;
            }

            return $a->getFecha() <=> $b->getFecha();
        });

        $alumno = $this->getUser();
        if (!$alumno instanceof User || !$examenSemanal->visiblePara($alumno)) {
            throw $this->createAccessDeniedException('Este examen no está asignado a tu usuario.');
        }

        $posicion = null;
        $miExamen = null;
        
        foreach ($examenes as $index => $examen) {
            if ($examen->getUsuario()->getId() === $alumno->getId()) {
                $posicion = $index + 1;
                $miExamen = $examen;
                break;
            }
        }

        return $this->render('examen_semanal_alumno/ranking.html.twig', [
            'examenSemanal' => $examenSemanal,
            'examenes' => $examenes,
            'posicion' => $posicion,
            'miExamen' => $miExamen,
        ]);
    }


    #[Route('/{id}/introducir-pdf', name: 'app_examen_semanal_alumno_introducir_pdf', methods: ['GET', 'POST'])]
    public function introducirPDF(Request $request, ExamenSemanal $examenSemanal, CalculoNota $calculoNota): Response
    {
        // Verificar que no sea profesor ni admin
        if ($this->isGranted('ROLE_PROFESOR') || $this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('Esta ruta es solo para alumnos.');
        }

        $alumno = $this->getUser();
        if (!$alumno instanceof User || !$examenSemanal->visiblePara($alumno)) {
            throw $this->createAccessDeniedException('Este examen no está asignado a tu usuario.');
        }

        // Verificar que el examen esté disponible
        if (!$examenSemanal->estaDisponible()) {
            $this->addFlash('error', 'Este examen no está disponible en este momento. Solo puedes introducir resultados cuando el período de realización está abierto.');
            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        if ($examenSemanal->isPsicotecnico()) {
            return $this->introducirPdfPsicotecnico($request, $examenSemanal, $calculoNota, $alumno);
        }

        // Verificar si ya existe un examen para este alumno y examen semanal
        $examenExistente = $this->examenRepository->createQueryBuilder('e')
            ->where('e.usuario = :usuario')
            ->andWhere('e.examenSemanal = :examenSemanal')
            ->setParameter('usuario', $alumno)
            ->setParameter('examenSemanal', $examenSemanal)
            ->getQuery()
            ->getOneOrNullResult();

        // Si ya existe un examen online, no puede introducir datos PDF
        if ($examenExistente && !$examenExistente->isRealizadoEnPDF()) {
            $this->addFlash('error', 'Ya has realizado este examen online. No puedes introducir datos de PDF.');
            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        // Si no existe, crear uno nuevo; si existe y es PDF, editar
        $examen = $examenExistente ?? new Examen();
        
        if (!$examenExistente) {
            // Configurar el examen nuevo
            $examen->setUsuario($alumno);
            $examen->setExamenSemanal($examenSemanal);
            $examen->setDificultad($examenSemanal->getDificultad());
            $examen->setNumeroPreguntas($examenSemanal->getNumeroPreguntas() ?? 0);
            $examen->setFecha(new \DateTime());
            $examen->setRealizadoEnPDF(true);
            $examen->setRespuestas([]);
            $examen->setPreguntasIds([]);
            
            // Agregar temas o temas municipales según corresponda
            if ($examenSemanal->getMunicipio() || $examenSemanal->getConvocatoria()) {
                foreach ($examenSemanal->getTemasMunicipales() as $temaMunicipal) {
                    $examen->addTemasMunicipale($temaMunicipal);
                }
                if ($examenSemanal->getMunicipio()) {
                    $examen->setMunicipio($examenSemanal->getMunicipio());
                }
                if ($examenSemanal->getConvocatoria()) {
                    $examen->setConvocatoria($examenSemanal->getConvocatoria());
                }
            } else {
                foreach ($examenSemanal->getTemas() as $tema) {
                    $examen->addTema($tema);
                }
            }
        }

        $form = $this->createForm(ExamenSemanalPDFType::class, $examen, [
            'examen_semanal' => $examenSemanal
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $numeroPreguntas = $examenSemanal->getNumeroPreguntas() ?? 1;
            $nota = $calculoNota->notaExamen((int) $examen->getAciertos(), (int) $examen->getErrores(), $numeroPreguntas);
            $examen->setNota(number_format($nota, 2, '.', ''));
            
            $examen->setRealizadoEnPDF(true);

            if (!$examenExistente) {
                $this->entityManager->persist($examen);
            }
            $this->entityManager->flush();

            $this->addFlash('success', 'Resultados del examen PDF guardados correctamente.');
            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        return $this->render('examen_semanal_alumno/introducir_pdf.html.twig', [
            'examenSemanal' => $examenSemanal,
            'form' => $form,
            'esEdicion' => $examenExistente !== null,
        ]);
    }

    private function introducirPdfPsicotecnico(Request $request, ExamenSemanal $examenSemanal, CalculoNota $calculoNota, User $alumno): Response
    {
        $existente = $this->entityManager->getRepository(ExamenPsicotecnico::class)->findOneBy([
            'usuario' => $alumno,
            'examenSemanal' => $examenSemanal,
        ]);
        $esPdf = $existente instanceof ExamenPsicotecnico && (($existente->getRespuestas()['_origen'] ?? null) === 'pdf');
        if ($existente instanceof ExamenPsicotecnico && !$esPdf) {
            $this->addFlash('error', 'Ya has realizado este examen online. No puedes introducir datos de PDF.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        $examen = new Examen();
        if ($esPdf && $existente instanceof ExamenPsicotecnico) {
            $examen->setAciertos((int) $existente->getAciertos());
            $examen->setErrores((int) $existente->getErrores());
            $examen->setEnBlanco($existente->getEnBlanco());
        }
        $form = $this->createForm(ExamenSemanalPDFType::class, $examen, [
            'examen_semanal' => $examenSemanal,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $total = $examenSemanal->getNumeroPreguntas() ?? count($examenSemanal->getEjerciciosIds());
            $nota = $calculoNota->notaPsicotecnico((int) $examen->getAciertos(), (int) $examen->getErrores(), max(1, $total));
            $registro = $esPdf ? $existente : new ExamenPsicotecnico();
            if (!$esPdf) {
                $registro->setUsuario($alumno);
                $registro->setExamenSemanal($examenSemanal);
                $registro->setPreguntasIds([]);
                $registro->setTipos([]);
            }
            $dificultad = $examenSemanal->getDificultadPsicotecnico();
            if ($dificultad !== null) {
                $registro->setDificultad($dificultad);
            }
            $registro->setDificultadNombre($examenSemanal->getDificultadLabel() !== '' ? $examenSemanal->getDificultadLabel() : 'Psicotécnico');
            $registro->setNumeroPreguntas(max(1, $total));
            $registro->setFecha(new \DateTime());
            $registro->setAciertos((int) $examen->getAciertos());
            $registro->setErrores((int) $examen->getErrores());
            $registro->setEnBlanco((int) $examen->getEnBlanco());
            $registro->setNota(number_format($nota, 2, '.', ''));
            $registro->setRespuestas(['_origen' => 'pdf']);
            if (!$esPdf) {
                $this->entityManager->persist($registro);
            }
            $this->entityManager->flush();
            $this->addFlash('success', 'Resultados del examen PDF guardados correctamente.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        return $this->render('examen_semanal_alumno/introducir_pdf.html.twig', [
            'examenSemanal' => $examenSemanal,
            'form' => $form,
            'esEdicion' => $esPdf,
        ]);
    }

    private function exigirAlumnoDelExamen(ExamenSemanal $examenSemanal): void
    {
        if ($this->isGranted('ROLE_PROFESOR') || $this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException('Esta ruta es solo para alumnos.');
        }
        $alumno = $this->getUser();
        if (!$alumno instanceof User || !$examenSemanal->visiblePara($alumno) || !$examenSemanal->isActivo() || $examenSemanal->isBorrador()) {
            throw $this->createAccessDeniedException('Este examen no está asignado a tu usuario.');
        }
    }

    private function descargarPdf(ExamenSemanal $examenSemanal, bool $mostrarRespuestas, ExamenSemanalImpresion $impresion, ExamenSemanalPdf $pdf): Response
    {
        $parametros = $impresion->parametros($examenSemanal, $mostrarRespuestas);
        if ($parametros === null) {
            $this->addFlash('error', 'No hay preguntas disponibles para este examen.');

            return $this->redirectToRoute('app_examen_semanal_alumno_index');
        }

        return $pdf->descarga($parametros);
    }
}

