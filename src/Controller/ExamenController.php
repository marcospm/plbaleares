<?php

namespace App\Controller;

use App\Entity\Examen;
use App\Entity\ExamenPsicotecnico;
use App\Entity\Pregunta;
use App\Entity\PreguntaMunicipal;
use App\Entity\User;
use App\Repository\FlashcardRepository;
use App\Service\FlashcardTexto;
use App\Form\ExamenIniciarType;
use App\Repository\ExamenRepository;
use App\Repository\ExamenBorradorRepository;
use App\Repository\PreguntaRepository;
use App\Repository\PreguntaMunicipalRepository;
use App\Repository\TemaRepository;
use App\Repository\TemaMunicipalRepository;
use App\Repository\MunicipioRepository;
use App\Repository\UserRepository;
use App\Repository\ConvocatoriaRepository;
use App\Repository\ConfiguracionExamenRepository;
use App\Repository\PreguntaRiesgoRepository;
use App\Entity\ExamenBorrador;
use App\Service\NotificacionService;
use App\Service\CalculoNota;
use App\Service\ConfiguracionExamenService;
use App\Service\PreguntaRiesgoService;
use App\Service\BoeLeyService;
use App\Service\BloquesTemario;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/examen')]
#[IsGranted('ROLE_USER')]
class ExamenController extends AbstractController
{
    public function __construct(
        private PreguntaRepository $preguntaRepository,
        private PreguntaMunicipalRepository $preguntaMunicipalRepository,
        private TemaRepository $temaRepository,
        private TemaMunicipalRepository $temaMunicipalRepository,
        private MunicipioRepository $municipioRepository,
        private ConvocatoriaRepository $convocatoriaRepository,
        private ExamenRepository $examenRepository,
        private ExamenBorradorRepository $examenBorradorRepository,
        private ConfiguracionExamenRepository $configuracionExamenRepository,
        private ConfiguracionExamenService $configuracionExamenService,
        private EntityManagerInterface $entityManager,
        private NotificacionService $notificacionService,
        private PreguntaRiesgoService $preguntaRiesgoService,
        private PreguntaRiesgoRepository $preguntaRiesgoRepository,
        private BoeLeyService $boeLeyService,
        private CalculoNota $calculoNota,
        private ?CacheItemPoolInterface $cache = null
    ) {
    }

    #[Route('/iniciar', name: 'app_examen_iniciar', methods: ['GET', 'POST'])]
    public function iniciar(Request $request, SessionInterface $session): Response
    {
        // Limpiar sesión de examen anterior si existe
        $session->remove('examen_preguntas');
        $session->remove('examen_respuestas');
        $session->remove('examen_config');
        $session->remove('examen_pregunta_actual');
        $session->remove('examen_preguntas_bloqueadas');
        $session->remove('examen_preguntas_riesgo');
        $session->remove('examen_tiempo_inicio'); // Limpiar tiempo de inicio al iniciar nuevo examen

        $municipioId = $request->query->getInt('municipio');
        $convocatoriaId = $request->query->getInt('convocatoria');
        $user = $this->getUser();
        
        // Verificar si el usuario tiene municipios activos
        // Los municipios accesibles se obtienen a través de las convocatorias
        $tieneMunicipiosActivos = false;
        if ($user) {
            $municipiosAccesibles = $user->getMunicipiosAccesibles();
            $tieneMunicipiosActivos = $municipiosAccesibles->count() > 0;
        }
        
        // Verificar si el usuario tiene convocatorias activas
        $tieneConvocatoriasActivas = false;
        if ($user) {
            $convocatoriasActivas = $this->convocatoriaRepository->findByUsuario($user);
            $tieneConvocatoriasActivas = count($convocatoriasActivas) > 0;
        }
        
        // Si hay un municipio en la URL, establecer datos iniciales para tipo municipal
        $formData = null;
        if ($municipioId > 0 && $tieneMunicipiosActivos) {
            $municipio = $this->municipioRepository->find($municipioId);
            if ($municipio && $user->tieneAccesoAMunicipio($municipio) && $municipio->isActivo()) {
                $formData = [
                    'tipoExamen' => 'municipal',
                    'municipio' => $municipio,
                ];
            }
        } elseif ($convocatoriaId > 0 && $tieneConvocatoriasActivas) {
            // Si hay una convocatoria en la URL, establecer datos iniciales para tipo convocatoria
            $convocatoria = $this->convocatoriaRepository->find($convocatoriaId);
            if ($convocatoria && $user->getConvocatorias()->contains($convocatoria) && $convocatoria->isActivo()) {
                $formData = [
                    'tipoExamen' => 'convocatoria',
                    'convocatoria' => $convocatoria,
                ];
            }
        }
        // Si no hay municipio ni convocatoria en la URL, no establecer tipoExamen para que muestre el placeholder
        
        $form = $this->createForm(ExamenIniciarType::class, $formData, [
            'user' => $user,
            'municipio_id' => $municipioId > 0 ? $municipioId : null,
            'convocatoria_id' => $convocatoriaId > 0 ? $convocatoriaId : null,
            'tiene_municipios_activos' => $tieneMunicipiosActivos,
            'tiene_convocatorias_activas' => $tieneConvocatoriasActivas,
        ]);
        $form->handleRequest($request);
        
        // Pasar variable a la vista para mostrar/ocultar opción municipal
        $mostrarOpcionMunicipal = $tieneMunicipiosActivos;

        if ($form->isSubmitted()) {
            if (!$form->isValid()) {
                // Si el formulario no es válido, mostrar errores
                $errors = [];
                foreach ($form->getErrors(true) as $error) {
                    $errors[] = $error->getMessage();
                    $this->addFlash('error', $error->getMessage());
                }
                // Si no hay errores específicos pero el formulario no es válido, puede ser un problema con los datos
                if (empty($errors)) {
                    $this->addFlash('error', 'El formulario no es válido. Por favor, verifica que hayas seleccionado al menos un tema, una dificultad y un número de preguntas.');
                }
                // Continuar para mostrar el formulario con errores y calcular preguntas disponibles
            } else {
                // Formulario válido, procesar
                $data = $form->getData();
                $tipoExamen = $data['tipoExamen'] ?? 'general';
                $municipio = $data['municipio'] ?? null;
                $temas = $data['temas'] ?? null;
                $temasMunicipales = $data['temasMunicipales'] ?? null;
                $dificultad = $data['dificultad'] ?? null;
                $numeroPreguntas = $data['numeroPreguntas'] ?? 20;

                if (empty($dificultad)) {
                    $this->addFlash('error', 'Debes seleccionar una dificultad.');
                    return $this->redirectToRoute('app_examen_iniciar');
                }

                $preguntas = [];
                $temasArray = [];
                $temasMunicipalesArray = [];
                $esMunicipal = false;
                $convocatoria = $data['convocatoria'] ?? null;

                if ($tipoExamen === 'convocatoria' && $convocatoria) {
                    // Verificar que el usuario tenga convocatorias activas
                    if (!$tieneConvocatoriasActivas) {
                        $this->addFlash('error', 'No tienes convocatorias activas asignadas. No puedes crear exámenes de convocatoria.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                    
                    // Verificar que la convocatoria esté activa
                    if (!$convocatoria->isActivo()) {
                        $this->addFlash('error', 'La convocatoria seleccionada no está activa.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                    
                    // Verificar que el usuario tenga acceso a la convocatoria
                    $user = $this->getUser();
                    if (!$user->getConvocatorias()->contains($convocatoria)) {
                        $this->addFlash('error', 'No tienes acceso a esta convocatoria.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                    
                    // Examen de convocatoria (municipal pero con múltiples municipios)
                    $esMunicipal = true;
                    
                    if ($temasMunicipales === null) {
                        $this->addFlash('error', 'No se recibieron temas municipales. Por favor, selecciona al menos un tema municipal.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }

                    if ($temasMunicipales instanceof \Doctrine\Common\Collections\Collection) {
                        $temasMunicipalesArray = $temasMunicipales->toArray();
                    } elseif (is_array($temasMunicipales)) {
                        $temasMunicipalesArray = $temasMunicipales;
                    } else {
                        $temasMunicipalesArray = [$temasMunicipales];
                    }
                    $temasMunicipalesArray = array_values(array_filter(
                        $temasMunicipalesArray,
                        static fn ($tema) => $tema->isActivo()
                    ));

                    if (empty($temasMunicipalesArray)) {
                        $this->addFlash('error', 'Debes seleccionar al menos un tema municipal.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }

                    // Verificar que los temas seleccionados pertenezcan a algún municipio de la convocatoria
                    $municipiosConvocatoria = $convocatoria->getMunicipios();
                    $municipiosIds = array_map(fn($m) => $m->getId(), $municipiosConvocatoria->toArray());
                    
                    foreach ($temasMunicipalesArray as $tema) {
                        if (!in_array($tema->getMunicipio()->getId(), $municipiosIds)) {
                            $this->addFlash('error', 'Los temas seleccionados deben pertenecer a algún municipio de la convocatoria seleccionada.');
                            return $this->redirectToRoute('app_examen_iniciar');
                        }
                    }

                    // Obtener preguntas municipales de todos los temas seleccionados
                    $preguntas = $this->preguntaMunicipalRepository->findByTemasMunicipales(
                        $temasMunicipalesArray,
                        $dificultad
                    );
                    
                    // Para exámenes de convocatoria, filtrar temas sin preguntas sin avisar
                    $temasConPreguntas = [];
                    foreach ($temasMunicipalesArray as $tema) {
                        $preguntasTema = array_filter($preguntas, function($p) use ($tema) {
                            return $p->getTemaMunicipal() && $p->getTemaMunicipal()->getId() === $tema->getId();
                        });
                        if (!empty($preguntasTema)) {
                            $temasConPreguntas[] = $tema;
                        }
                    }
                    // Actualizar temasMunicipalesArray para solo incluir temas con preguntas
                    $temasMunicipalesArray = $temasConPreguntas;
                } elseif ($tipoExamen === 'municipal' && $municipio) {
                    // Verificar que el usuario tenga municipios activos
                    if (!$tieneMunicipiosActivos) {
                        $this->addFlash('error', 'No tienes municipios activos asignados. No puedes crear exámenes municipales.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                    
                    // Verificar que el municipio esté activo
                    if (!$municipio->isActivo()) {
                        $this->addFlash('error', 'El municipio seleccionado no está activo.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                    
                    // Examen municipal
                    $esMunicipal = true;
                    
                    if ($temasMunicipales === null) {
                        $this->addFlash('error', 'No se recibieron temas municipales. Por favor, selecciona al menos un tema municipal.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }

                    if ($temasMunicipales instanceof \Doctrine\Common\Collections\Collection) {
                        $temasMunicipalesArray = $temasMunicipales->toArray();
                    } elseif (is_array($temasMunicipales)) {
                        $temasMunicipalesArray = $temasMunicipales;
                    } else {
                        $temasMunicipalesArray = [$temasMunicipales];
                    }
                    $temasMunicipalesArray = array_values(array_filter(
                        $temasMunicipalesArray,
                        static fn ($tema) => $tema->isActivo()
                    ));

                    if (empty($temasMunicipalesArray)) {
                        $this->addFlash('error', 'Debes seleccionar al menos un tema municipal.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }

                    // Verificar que el usuario tenga acceso al municipio a través de sus convocatorias
                    $user = $this->getUser();
                    if (!$user->tieneAccesoAMunicipio($municipio)) {
                        $this->addFlash('error', 'No tienes acceso a este municipio. Debes estar asignado a la convocatoria que contiene este municipio.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }

                    // Obtener preguntas municipales
                    $preguntas = $this->preguntaMunicipalRepository->findByTemasMunicipales(
                        $temasMunicipalesArray,
                        $dificultad
                    );
                    
                    // Verificar qué temas tienen preguntas y cuáles no
                    $temasSinPreguntas = [];
                    $temasConPreguntas = [];
                    foreach ($temasMunicipalesArray as $tema) {
                        $preguntasTema = array_filter($preguntas, function($p) use ($tema) {
                            return $p->getTemaMunicipal() && $p->getTemaMunicipal()->getId() === $tema->getId();
                        });
                        if (empty($preguntasTema)) {
                            $temasSinPreguntas[] = $tema->getNombre() . ' (' . $tema->getMunicipio()->getNombre() . ')';
                        } else {
                            $temasConPreguntas[] = $tema;
                        }
                    }
                    
                    // Para exámenes municipales, avisar sobre temas sin preguntas
                    if ($tipoExamen === 'municipal' && !empty($temasSinPreguntas)) {
                        $this->addFlash('warning', 'Los siguientes temas no tienen preguntas disponibles y no se incluirán en el examen: ' . implode(', ', $temasSinPreguntas));
                    }
                    // Para exámenes de convocatoria, simplemente ignorar temas sin preguntas sin avisar
                    
                    // Actualizar temasMunicipalesArray para solo incluir temas con preguntas
                    $temasMunicipalesArray = $temasConPreguntas;
                    
                    // Validar que después de filtrar, quede al menos un tema con preguntas
                    if (empty($temasMunicipalesArray)) {
                        if ($tipoExamen === 'convocatoria') {
                            $this->addFlash('error', 'Ninguno de los temas seleccionados tiene preguntas disponibles para la dificultad seleccionada. Por favor, selecciona otros temas o dificultad.');
                        } else {
                            $this->addFlash('error', 'Ninguno de los temas seleccionados tiene preguntas disponibles para la dificultad seleccionada. Por favor, selecciona otros temas o dificultad.');
                        }
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                } else {
                    // Examen general
                    if ($temas === null) {
                        $this->addFlash('error', 'No se recibieron temas. Por favor, selecciona al menos un tema.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }

                    if ($temas instanceof \Doctrine\Common\Collections\Collection) {
                        $temasArray = $temas->toArray();
                    } elseif (is_array($temas)) {
                        $temasArray = $temas;
                    } else {
                        $temasArray = [$temas];
                    }
                    $temasArray = array_values(array_filter(
                        $temasArray,
                        static fn ($tema) => $tema->isActivo()
                    ));

                    if (empty($temasArray)) {
                        $this->addFlash('error', 'Debes seleccionar al menos un tema.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                    
                    // Obtener preguntas activas de los temas seleccionados con la dificultad
                    // Incluir también preguntas con dificultad "indeterminado"
                    $preguntas = $this->preguntaRepository->createQueryBuilder('p')
                        ->where('(p.dificultad = :dificultad OR p.dificultad = :indeterminado)')
                        ->andWhere('p.tema IN (:temas)')
                        ->andWhere('p.activo = :activo')
                        ->andWhere('p.reservadaExamen = false')
                        ->setParameter('dificultad', $dificultad)
                        ->setParameter('indeterminado', 'indeterminado')
                        ->setParameter('temas', $temasArray)
                        ->setParameter('activo', true)
                        ->getQuery()
                        ->getResult();
                }

                // Validar que haya al menos una pregunta
                if (count($preguntas) === 0) {
                    if ($tipoExamen === 'convocatoria') {
                        $this->addFlash('error', 'Ninguno de los temas seleccionados tiene preguntas disponibles para la dificultad seleccionada. Por favor, selecciona otros temas o dificultad.');
                    } else {
                        $this->addFlash('error', 'No hay preguntas disponibles para los temas y dificultad seleccionados. Por favor, selecciona otros temas o dificultad.');
                    }
                    return $this->redirectToRoute('app_examen_iniciar');
                }

                $soloFalladas = (bool) ($data['soloFalladas'] ?? false);
                if ($soloFalladas) {
                    $preguntas = $this->filtrarPreguntasFalladas($preguntas, $user, $esMunicipal);
                    if (count($preguntas) === 0) {
                        $this->addFlash('error', 'No tienes preguntas falladas en los temas y la dificultad elegidos. Cuando falles alguna en un examen, podrás practicarla aquí. Si después la aciertas, dejará de salir.');
                        return $this->redirectToRoute('app_examen_iniciar');
                    }
                }

                // Si hay menos preguntas de las solicitadas, usar todas las disponibles
                $preguntasDisponibles = count($preguntas);
                $preguntasAUsar = $numeroPreguntas; // Intentar obtener el número solicitado (puede que se complete con repetición)

                // Para exámenes generales, usar distribución por porcentajes si está configurada
                if (!$esMunicipal) {
                    $preguntasSeleccionadas = $this->distribuirPreguntasPorPorcentajes($preguntas, $temasArray, $preguntasAUsar);
                } else {
                    // Para exámenes municipales, usar la lógica original
                    shuffle($preguntas);
                    $preguntasSeleccionadas = $this->seleccionarPreguntasSinRepetirArticulos($preguntas, $preguntasAUsar);
                }
                
                // Verificar cuántas preguntas se seleccionaron realmente
                $preguntasFinales = count($preguntasSeleccionadas);
                
                // Determinar si se usó repetición de artículos
                // Contar cuántas preguntas únicas hay sin repetir artículos
                $preguntasSinRepetir = 0;
                $articulosUsadosTemp = [];
                foreach ($preguntas as $p) {
                    $articuloId = null;
                    if (method_exists($p, 'getArticulo')) {
                        $articulo = $p->getArticulo();
                        $articuloId = $articulo ? $articulo->getId() : null;
                    }
                    if ($articuloId === null || !in_array($articuloId, $articulosUsadosTemp)) {
                        $preguntasSinRepetir++;
                        if ($articuloId !== null) {
                            $articulosUsadosTemp[] = $articuloId;
                        }
                    }
                }
                // Se usó repetición si se alcanzó el número solicitado pero había menos preguntas sin repetir artículos
                $seUsoRepeticion = ($preguntasFinales == $numeroPreguntas && $preguntasSinRepetir < $numeroPreguntas);
                
                // Mostrar mensajes informativos
                if ($preguntasFinales < $numeroPreguntas) {
                    // No se alcanzó el número solicitado
                    if ($preguntasFinales < $preguntasDisponibles) {
                        // Hay más preguntas disponibles pero no se pudieron usar todas (probablemente por falta de preguntas diferentes)
                        $this->addFlash('info', 'Solo hay ' . $preguntasFinales . ' preguntas disponibles (se permitió repetición de artículos). El examen se realizará con todas las preguntas disponibles.');
                    } else {
                        // Se usaron todas las preguntas disponibles sin repetición
                        $this->addFlash('info', 'Solo hay ' . $preguntasDisponibles . ' preguntas disponibles. El examen se realizará con todas las preguntas disponibles.');
                    }
                } elseif ($seUsoRepeticion) {
                    // Se alcanzó el número usando repetición de artículos
                    $this->addFlash('info', 'Se completaron las ' . $numeroPreguntas . ' preguntas permitiendo repetición de artículos para alcanzar el número solicitado.');
                }
                
                $preguntasIds = array_map(fn($p) => $p->getId(), $preguntasSeleccionadas);

                // Obtener tiempo límite del formulario (por defecto 60 minutos)
                $tiempoLimite = $data['tiempoLimite'] ?? 60;
                
                // Obtener modo estudio (solo para exámenes no semanales)
                // Los exámenes semanales no tienen modo estudio
                $modoEstudio = false; // Por defecto desactivado
                if (!isset($config['examen_semanal_id'])) {
                    $modoEstudio = $data['modoEstudio'] ?? false;
                }
                
                // Guardar en sesión
                $config = [
                    'dificultad' => $dificultad,
                    'numero_preguntas' => $preguntasAUsar,
                    'es_municipal' => $esMunicipal,
                    'tiempo_limite' => $tiempoLimite, // Tiempo en minutos
                    'modo_estudio' => $modoEstudio, // Modo estudio activado
                    'solo_falladas' => $soloFalladas,
                ];
                
                if ($esMunicipal) {
                    if ($tipoExamen === 'convocatoria' && $convocatoria) {
                        $config['convocatoria_id'] = $convocatoria->getId();
                        $config['municipio_id'] = null; // No hay un municipio específico, es de múltiples municipios
                    } else {
                        $config['municipio_id'] = $municipio->getId();
                    }
                    $config['temas_municipales'] = array_map(fn($t) => $t->getId(), $temasMunicipalesArray);
                } else {
                    $config['temas'] = array_map(fn($t) => $t->getId(), $temasArray);
                }
                
                $session->set('examen_preguntas', $preguntasIds);
                $session->set('examen_respuestas', []);
                $session->set('examen_config', $config);
                $session->set('examen_pregunta_actual', 0);
                $session->set('examen_preguntas_bloqueadas', []); // Preguntas bloqueadas en modo estudio
                $session->set('examen_preguntas_riesgo', []); // Preguntas marcadas como riesgo
                // Guardar tiempo de inicio del examen en la sesión para persistencia entre navegaciones
                $session->set('examen_tiempo_inicio', time());

                // Guardar automáticamente en borrador al iniciar el examen
                // Permite múltiples borradores - no se eliminan los anteriores
                $user = $this->getUser();
                $examenSemanalId = $config['examen_semanal_id'] ?? null;
                $this->guardarBorrador($session, $user, null, $examenSemanalId);

                return $this->redirectToRoute('app_examen_pregunta', ['numero' => 1]);
            }
        }

        // Calcular preguntas disponibles para mostrar (solo si hay datos seleccionados)
        $preguntasDisponibles = null; // null = no calcular todavía
        
        // Intentar obtener datos del formulario para mostrar preguntas disponibles
        $data = $form->getData();
        
        // Si el formulario fue enviado pero no es válido, intentar obtener datos del request
        if ($form->isSubmitted() && !$form->isValid()) {
            $submittedData = $request->request->all()['examen_iniciar'] ?? [];
            
            $tipoExamen = $submittedData['tipoExamen'] ?? 'general';
            $dificultad = $submittedData['dificultad'] ?? null;
            
            if ($tipoExamen === 'municipal' && isset($submittedData['municipio']) && !empty($submittedData['municipio'])
                && isset($submittedData['temasMunicipales']) && is_array($submittedData['temasMunicipales']) && !empty($submittedData['temasMunicipales'])
                && !empty($dificultad)) {
                
                $temaMunicipalIds = array_filter(array_map('intval', $submittedData['temasMunicipales']));
                if (!empty($temaMunicipalIds)) {
                    $temasMunicipalesEntidades = $this->temaMunicipalRepository->findBy(['id' => $temaMunicipalIds, 'activo' => true]);
                    if (!empty($temasMunicipalesEntidades)) {
                        $preguntas = $this->preguntaMunicipalRepository->findByTemasMunicipales(
                            $temasMunicipalesEntidades,
                            $dificultad
                        );
                        if (!empty($submittedData['soloFalladas'])) {
                            $preguntas = $this->filtrarPreguntasFalladas($preguntas, $user, true);
                        }
                        $preguntasDisponibles = count($preguntas);
                    }
                }
            } elseif (isset($submittedData['temas']) && is_array($submittedData['temas']) && !empty($submittedData['temas']) 
                && !empty($dificultad)) {
                
                $temaIds = array_filter(array_map('intval', $submittedData['temas']));
                if (!empty($temaIds)) {
                    // Cargar las entidades Tema desde los IDs
                    $temasEntidades = $this->temaRepository->findBy(['id' => $temaIds, 'activo' => true]);
                    if (!empty($temasEntidades)) {
                        // Incluir también preguntas con dificultad "indeterminado"
                        $preguntas = $this->preguntaRepository->createQueryBuilder('p')
                            ->where('(p.dificultad = :dificultad OR p.dificultad = :indeterminado)')
                            ->andWhere('p.tema IN (:temas)')
                            ->andWhere('p.activo = :activo')
                            ->andWhere('p.reservadaExamen = false')
                            ->setParameter('dificultad', $dificultad)
                            ->setParameter('indeterminado', 'indeterminado')
                            ->setParameter('temas', $temasEntidades)
                            ->setParameter('activo', true)
                            ->getQuery()
                            ->getResult();
                        if (!empty($submittedData['soloFalladas'])) {
                            $preguntas = $this->filtrarPreguntasFalladas($preguntas, $user, false);
                        }
                        $preguntasDisponibles = count($preguntas);
                    }
                }
            }
        } elseif ($data && isset($data['temas']) && !empty($data['temas']) && isset($data['dificultad']) && !empty($data['dificultad'])) {
            // Si hay datos del formulario válidos (aunque no se haya enviado)
            $temas = $data['temas'];
            $dificultad = $data['dificultad'];
            
            // Convertir temas a array
            if ($temas instanceof \Doctrine\Common\Collections\Collection) {
                $temasArray = $temas->toArray();
            } elseif (is_array($temas)) {
                $temasArray = $temas;
            } elseif ($temas !== null) {
                $temasArray = [$temas];
            } else {
                $temasArray = [];
            }
            
            // Solo calcular si realmente hay temas y dificultad seleccionados
            if (!empty($temasArray) && !empty($dificultad)) {
                // Incluir también preguntas con dificultad "indeterminado"
                $preguntas = $this->preguntaRepository->createQueryBuilder('p')
                    ->where('(p.dificultad = :dificultad OR p.dificultad = :indeterminado)')
                    ->andWhere('p.tema IN (:temas)')
                    ->andWhere('p.activo = :activo')
                    ->andWhere('p.reservadaExamen = false')
                    ->setParameter('dificultad', $dificultad)
                    ->setParameter('indeterminado', 'indeterminado')
                    ->setParameter('temas', $temasArray)
                    ->setParameter('activo', true)
                    ->getQuery()
                    ->getResult();
                if (!empty($data['soloFalladas'])) {
                    $preguntas = $this->filtrarPreguntasFalladas($preguntas, $user, false);
                }
                $preguntasDisponibles = count($preguntas);
            }
        }

        // Obtener borradores del usuario (excluyendo exámenes semanales que tienen su propia lista)
        // Cargar borradores excluyendo los de tipo "plantilla" (estos se muestran en su propia sección)
        // y excluyendo exámenes semanales que tienen su propia lista
        $borradores = $this->examenBorradorRepository->createQueryBuilder('b')
            ->where('b.usuario = :usuario')
            ->andWhere('b.examenSemanal IS NULL')
            ->andWhere('b.tipoExamen != :tipoPlantilla OR b.tipoExamen IS NULL')
            ->andWhere('b.tipoExamen != :tipoPsicotecnico OR b.tipoExamen IS NULL')
            ->setParameter('usuario', $user)
            ->setParameter('tipoPlantilla', 'plantilla')
            ->setParameter('tipoPsicotecnico', 'psicotecnico')
            ->orderBy('b.fechaActualizacion', 'DESC')
            ->getQuery()
            ->getResult();

        // Obtener municipios y convocatorias para mostrar en los borradores
        $municipios = [];
        $convocatorias = [];
        foreach ($borradores as $borrador) {
            $config = $borrador->getConfig();
            if (isset($config['municipio_id'])) {
                $municipioId = $config['municipio_id'];
                if (!isset($municipios[$municipioId])) {
                    $municipio = $this->municipioRepository->find($municipioId);
                    if ($municipio) {
                        $municipios[$municipioId] = $municipio;
                    }
                }
            }
            if (isset($config['convocatoria_id'])) {
                $convocatoriaId = $config['convocatoria_id'];
                if (!isset($convocatorias[$convocatoriaId])) {
                    $convocatoria = $this->convocatoriaRepository->find($convocatoriaId);
                    if ($convocatoria) {
                        $convocatorias[$convocatoriaId] = $convocatoria;
                    }
                }
            }
        }

        // Verificar si hay temas disponibles para el municipio o convocatoria seleccionado
        $hayTemasDisponibles = null;
        $municipioSeleccionado = null;
        $convocatoriaSeleccionada = null;
        
        if ($municipioId > 0) {
            $municipioSeleccionado = $this->municipioRepository->find($municipioId);
            if ($municipioSeleccionado) {
                $temasMunicipales = $this->temaMunicipalRepository->findBy([
                    'municipio' => $municipioSeleccionado,
                    'activo' => true
                ]);
                $hayTemasDisponibles = count($temasMunicipales) > 0;
            }
        } elseif ($convocatoriaId > 0) {
            $convocatoriaSeleccionada = $this->convocatoriaRepository->find($convocatoriaId);
            if ($convocatoriaSeleccionada) {
                $municipiosConvocatoria = $convocatoriaSeleccionada->getMunicipios();
                $municipiosIds = array_map(fn($m) => $m->getId(), $municipiosConvocatoria->toArray());
                
                if (!empty($municipiosIds)) {
                    $temasMunicipales = $this->temaMunicipalRepository->createQueryBuilder('t')
                        ->innerJoin('t.municipio', 'm')
                        ->where('m.id IN (:municipiosIds)')
                        ->andWhere('t.activo = :activo')
                        ->setParameter('municipiosIds', $municipiosIds)
                        ->setParameter('activo', true)
                        ->getQuery()
                        ->getResult();
                    $hayTemasDisponibles = count($temasMunicipales) > 0;
                } else {
                    $hayTemasDisponibles = false;
                }
            }
        }

        return $this->render('examen/iniciar.html.twig', [
            'form' => $form,
            'preguntasDisponibles' => $preguntasDisponibles,
            'mostrarOpcionMunicipal' => $mostrarOpcionMunicipal,
            'borradores' => $borradores,
            'municipios' => $municipios,
            'convocatorias' => $convocatorias,
            'hayTemasDisponibles' => $hayTemasDisponibles,
            'municipioSeleccionado' => $municipioSeleccionado,
            'convocatoriaSeleccionada' => $convocatoriaSeleccionada,
        ]);
    }

    #[Route('/pregunta/{numero}', name: 'app_examen_pregunta', methods: ['GET', 'POST'])]
    public function pregunta(int $numero, Request $request, SessionInterface $session): Response
    {
        $user = $this->getUser();
        $preguntasIds = $session->get('examen_preguntas', []);
        $respuestas = $session->get('examen_respuestas', []);
        $config = $session->get('examen_config', []);
        $preguntaActual = $session->get('examen_pregunta_actual', 0);
        $preguntasRiesgo = $session->get('examen_preguntas_riesgo', []);

        if (empty($preguntasIds)) {
            $this->addFlash('error', 'No hay un examen activo. Por favor, inicia un nuevo examen.');
            return $this->redirectToRoute('app_examen_iniciar');
        }

        $numero = max(1, min($numero, count($preguntasIds)));
        $indice = $numero - 1;

        if ($indice < 0 || $indice >= count($preguntasIds)) {
            return $this->redirectToRoute('app_examen_resultado');
        }

        $esMunicipal = $config['es_municipal'] ?? false;
        
        // Pre-cargar todas las preguntas del examen para evitar N+1 queries
        // Esto es especialmente útil en modo estudio donde se accede a todas las preguntas
        $modoEstudio = false;
        $preguntasMap = null;
        
        if (!isset($config['examen_semanal_id'])) {
            $modoEstudio = $config['modo_estudio'] ?? false;
            
            // Pre-cargar todas las preguntas en batch
            if ($esMunicipal) {
                $todasPreguntas = $this->preguntaMunicipalRepository->findByIds($preguntasIds);
            } else {
                $todasPreguntas = $this->preguntaRepository->findByIds($preguntasIds);
            }
            
            // Crear un mapa por ID para acceso rápido
            $preguntasMap = [];
            foreach ($todasPreguntas as $p) {
                $preguntasMap[$p->getId()] = $p;
            }
            
            // Obtener la pregunta actual del mapa
            $pregunta = $preguntasMap[$preguntasIds[$indice]] ?? null;
        } else {
            // Para exámenes semanales, solo cargar la pregunta actual
            if ($esMunicipal) {
                $pregunta = $this->preguntaMunicipalRepository->find($preguntasIds[$indice]);
            } else {
                $pregunta = $this->preguntaRepository->find($preguntasIds[$indice]);
            }
        }
        
        if (!$pregunta) {
            $this->addFlash('error', 'Pregunta no encontrada.');
            return $this->redirectToRoute('app_examen_iniciar');
        }
        
        $preguntasBloqueadas = $session->get('examen_preguntas_bloqueadas', []);
        $preguntaBloqueada = in_array($pregunta->getId(), $preguntasBloqueadas);
        
        if ($request->isMethod('POST')) {
            $respuesta = $request->request->get('respuesta');
            if (in_array($respuesta, ['A', 'B', 'C', 'D'])) {
                $respuestas[$pregunta->getId()] = $respuesta;
                $session->set('examen_respuestas', $respuestas);
                
                // En modo estudio, bloquear la pregunta después de responder
                if ($modoEstudio && !$preguntaBloqueada) {
                    $preguntasBloqueadas[] = $pregunta->getId();
                    $session->set('examen_preguntas_bloqueadas', $preguntasBloqueadas);
                    $preguntaBloqueada = true;
                }
            }

            // Manejar checkbox "Me la juego"
            $esRiesgo = $request->request->getBoolean('me_la_juego', false);
            $preguntaId = (int) $pregunta->getId();
            
            // Asegurar que $preguntasRiesgo sea un array y normalizar los IDs a enteros
            if (!is_array($preguntasRiesgo)) {
                $preguntasRiesgo = [];
            }
            $preguntasRiesgo = array_map('intval', $preguntasRiesgo);
            
            if ($esRiesgo) {
                // Marcar como riesgo
                if (!in_array($preguntaId, $preguntasRiesgo, true)) {
                    $preguntasRiesgo[] = $preguntaId;
                }
            } else {
                // Desmarcar
                $preguntasRiesgo = array_values(array_filter($preguntasRiesgo, function($id) use ($preguntaId) {
                    return (int) $id !== $preguntaId;
                }));
            }
            // Guardar en sesión asegurando que los IDs sean enteros
            $preguntasRiesgo = array_map('intval', $preguntasRiesgo);
            $session->set('examen_preguntas_riesgo', array_values(array_unique($preguntasRiesgo)));
            
            // Determinar siguiente acción
            $accion = $request->request->get('accion');
            $numeroDestino = $request->request->getInt('numero_destino');
            
            // Si es una petición AJAX solo para actualizar el checkbox (sin respuesta ni acción), devolver JSON
            // Verificar tanto isXmlHttpRequest() como el header X-Requested-With manualmente
            $isAjax = $request->isXmlHttpRequest() || 
                     $request->headers->get('X-Requested-With') === 'XMLHttpRequest' ||
                     str_contains($request->headers->get('Accept', ''), 'application/json');
            
            // Si es AJAX y solo se está actualizando el checkbox (sin respuesta y sin acción específica)
            if ($isAjax && empty($respuesta) && empty($accion) && $numeroDestino <= 0) {
                return $this->json([
                    'success' => true,
                    'esRiesgo' => $esRiesgo,
                    'preguntaId' => $preguntaId,
                ]);
            }
            
            // Si la acción es anular respuesta (solo para peticiones no AJAX, mantener compatibilidad)
            if ($accion === 'anular_respuesta' && !$request->isXmlHttpRequest()) {
                // Eliminar la respuesta de la sesión
                if (isset($respuestas[$pregunta->getId()])) {
                    unset($respuestas[$pregunta->getId()]);
                    $session->set('examen_respuestas', $respuestas);
                }
                
                // En modo estudio, desbloquear la pregunta si estaba bloqueada
                if ($modoEstudio && $preguntaBloqueada) {
                    $preguntasBloqueadas = array_values(array_filter($preguntasBloqueadas, function($id) use ($pregunta) {
                        return $id !== $pregunta->getId();
                    }));
                    $session->set('examen_preguntas_bloqueadas', $preguntasBloqueadas);
                }
                
                // Redirigir a la misma pregunta para actualizar la vista
                return $this->redirectToRoute('app_examen_pregunta', ['numero' => $numero]);
            }
            
            // Si la acción es guardar borrador
            if ($accion === 'guardar_borrador') {
                $tiempoRestante = $request->request->getInt('tiempo_restante');
                $examenSemanalId = $config['examen_semanal_id'] ?? null;
                $this->guardarBorrador($session, $user, $tiempoRestante, $examenSemanalId);
                
                if ($examenSemanalId) {
                    $this->addFlash('success', 'Examen guardado en borrador. Puedes continuarlo más tarde desde la lista de exámenes semanales.');
                    return $this->redirectToRoute('app_examen_semanal_alumno_index');
                } else {
                    $this->addFlash('success', 'Examen guardado en borrador. Puedes continuarlo más tarde desde la página de inicio.');
                    return $this->redirectToRoute('app_examen_iniciar');
                }
            }
            
            // En modo estudio, si se respondió sin acción específica y es AJAX, devolver JSON
            if ($modoEstudio && $preguntaBloqueada && empty($accion) && $numeroDestino <= 0 && $isAjax) {
                // Devolver información para actualizar la UI sin recargar
                $respuestaCorrecta = $pregunta->getRespuestaCorrecta();
                $retroalimentacion = $pregunta->getRetroalimentacion();
                $explicacion = null;
                $textoLegal = null;
                
                if (!$esMunicipal && $pregunta->getArticulo()) {
                    $explicacion = $pregunta->getArticulo()->getExplicacion();
                    $textoLegal = $pregunta->getArticulo()->getTextoLegal();
                }

                $leyActualizada = false;
                $infoActualizacionLey = null;
                if (!$esMunicipal && $pregunta->getLey()) {
                    $ley = $pregunta->getLey();
                    $leyActualizada = $this->boeLeyService->isLeyActualizadaEnAno($ley);
                    if ($leyActualizada) {
                        $info = $this->boeLeyService->getInfoActualizacionLey($ley);
                        if ($info) {
                            $infoActualizacionLey = [
                                'ano' => $info['ano'],
                                'fecha' => $info['fecha']->format('d/m/Y'),
                                'ley_nombre' => $info['ley_nombre'],
                            ];
                        }
                    }
                }
                
                // Obtener la respuesta actual del alumno
                $respuestaActual = $respuestas[$pregunta->getId()] ?? null;
                
                // Calcular si la respuesta es correcta
                $respuestaCorrectaStr = strtoupper(trim($respuestaCorrecta ?? ''));
                $respuestaAlumnoStr = strtoupper(trim($respuestaActual ?? ''));
                $esCorrecta = ($respuestaCorrectaStr === $respuestaAlumnoStr);
                
                // Obtener estado de todas las preguntas para actualizar la guía
                $estadoPreguntas = [];
                foreach ($preguntasIds as $idx => $preguntaIdEstado) {
                    $numPregunta = $idx + 1;
                    $tieneRespuesta = isset($respuestas[$preguntaIdEstado]);
                    $esActual = ($numPregunta === $numero);
                    $esCorrectaPregunta = null;

                    if ($tieneRespuesta) {
                        $preguntaTemp = (is_array($preguntasMap) && isset($preguntasMap[$preguntaIdEstado]))
                            ? $preguntasMap[$preguntaIdEstado]
                            : null;
                        if (!$preguntaTemp) {
                            $preguntaTemp = $esMunicipal
                                ? $this->preguntaMunicipalRepository->find($preguntaIdEstado)
                                : $this->preguntaRepository->find($preguntaIdEstado);
                        }
                        if ($preguntaTemp) {
                            $respCorrectaTemp = strtoupper(trim($preguntaTemp->getRespuestaCorrecta() ?? ''));
                            $respAlumnoTemp = strtoupper(trim((string) $respuestas[$preguntaIdEstado]));
                            $esCorrectaPregunta = ($respCorrectaTemp !== '' && $respCorrectaTemp === $respAlumnoTemp);
                        }
                    }

                    $estadoPreguntas[$numPregunta] = [
                        'tieneRespuesta' => $tieneRespuesta,
                        'esActual' => $esActual,
                        'esCorrecta' => $esCorrectaPregunta,
                    ];
                }
                
                return $this->json([
                    'success' => true,
                    'respuestaCorrecta' => $respuestaCorrecta,
                    'respuestaAlumno' => $respuestaActual,
                    'esCorrecta' => $esCorrecta,
                    'retroalimentacion' => $this->markdownAHtml($retroalimentacion),
                    'explicacion' => $this->markdownAHtml($explicacion),
                    'textoLegal' => $textoLegal,
                    'leyActualizada' => $leyActualizada,
                    'infoActualizacionLey' => $infoActualizacionLey,
                    'estadoPreguntas' => $estadoPreguntas,
                ]);
            }
            
            // En modo estudio, si se respondió sin acción específica, redirigir a la misma pregunta para mostrar feedback
            if ($modoEstudio && $preguntaBloqueada && empty($accion) && $numeroDestino <= 0) {
                return $this->redirectToRoute('app_examen_pregunta', ['numero' => $numero]);
            }
            
            // Si hay un número destino específico, redirigir allí
            if ($numeroDestino > 0 && $numeroDestino >= 1 && $numeroDestino <= count($preguntasIds)) {
                return $this->redirectToRoute('app_examen_pregunta', ['numero' => $numeroDestino]);
            }
            
            if ($accion === 'anterior' && $indice > 0) {
                return $this->redirectToRoute('app_examen_pregunta', ['numero' => $numero - 1]);
            } elseif ($accion === 'siguiente' && $indice < count($preguntasIds) - 1) {
                return $this->redirectToRoute('app_examen_pregunta', ['numero' => $numero + 1]);
            } elseif ($accion === 'finalizar') {
                return $this->redirectToRoute('app_examen_resultado');
            }
        }

        $respuestaActual = $respuestas[$pregunta->getId()] ?? null;
        $esUltima = ($indice === count($preguntasIds) - 1);
        $esPrimera = ($indice === 0);
        
        // Verificar si la pregunta actual está marcada como riesgo en la sesión del examen actual
        // NOTA: No precargamos las preguntas marcadas previamente desde la BD porque
        // cada examen debe decidirse independientemente si una pregunta es de riesgo
        $preguntaMarcadaComoRiesgo = in_array($pregunta->getId(), $preguntasRiesgo);
        
        // Obtener respuesta correcta y retroalimentación para modo estudio
        // Mostrar solo cuando está en modo estudio y la pregunta está bloqueada (después de responder)
        $respuestaCorrecta = null;
        $retroalimentacion = null;
        if ($modoEstudio && $preguntaBloqueada) {
            $respuestaCorrecta = $pregunta->getRespuestaCorrecta();
            $retroalimentacion = $pregunta->getRetroalimentacion();
        }
        
        // Calcular porcentajes de acierto por tema para preguntas de riesgo
        // SOLO para el tema de la pregunta actual (no para todos los temas del examen)
        $porcentajesRiesgoPorTema = [];
        if (!$esMunicipal) {
            // Obtener solo el tema de la pregunta actual
            $temaActual = $pregunta->getTema();
            if ($temaActual) {
                $temaIdActual = $temaActual->getId();
                $porcentajesTemp = $this->preguntaRiesgoService->calcularPorcentajesPorTema($user, [$temaIdActual]);
                // Solo incluir si hay datos para este tema
                if (isset($porcentajesTemp[$temaIdActual])) {
                    $porcentajesRiesgoPorTema[$temaIdActual] = $porcentajesTemp[$temaIdActual];
                }
            }
        } else {
            // Para municipales, obtener solo el tema municipal de la pregunta actual
            $temaMunicipalActual = $pregunta->getTemaMunicipal();
            if ($temaMunicipalActual) {
                $temaMunicipalIdActual = $temaMunicipalActual->getId();
                $porcentajesTemp = $this->preguntaRiesgoService->calcularPorcentajesPorTemaMunicipal($user, [$temaMunicipalIdActual]);
                // Solo incluir si hay datos para este tema
                if (isset($porcentajesTemp[$temaMunicipalIdActual])) {
                    $porcentajesRiesgoPorTema[$temaMunicipalIdActual] = $porcentajesTemp[$temaMunicipalIdActual];
                }
            }
        }

        // Calcular porcentajes por tema
        $porcentajesPorTema = [];
        if (!$esMunicipal && !empty($preguntasIds)) {
            // Obtener todos los temas seleccionados en la configuración del examen
            $temas = $this->temaRepository->findBy(['id' => $config['temas'] ?? []]);
            $preguntasPorTema = [];
            
            // Cargar todas las preguntas de una vez con sus temas (evitar N+1)
            $preguntas = $this->preguntaRepository->createQueryBuilder('p')
                ->leftJoin('p.tema', 't')
                ->addSelect('t')
                ->where('p.id IN (:ids)')
                ->setParameter('ids', $preguntasIds)
                ->getQuery()
                ->getResult();
            
            // Contar preguntas por tema en el examen actual
            foreach ($preguntas as $preguntaTemp) {
                if ($preguntaTemp && $preguntaTemp->getTema()) {
                    $temaId = $preguntaTemp->getTema()->getId();
                    if (!isset($preguntasPorTema[$temaId])) {
                        $preguntasPorTema[$temaId] = 0;
                    }
                    $preguntasPorTema[$temaId]++;
                }
            }
            
            // Calcular porcentajes para todos los temas seleccionados
            $totalPreguntas = count($preguntasIds);
            foreach ($temas as $tema) {
                $temaId = $tema->getId();
                $cantidad = $preguntasPorTema[$temaId] ?? 0;
                $porcentaje = $totalPreguntas > 0 ? round(($cantidad / $totalPreguntas) * 100, 1) : 0;
                $porcentajesPorTema[$temaId] = [
                    'nombre' => $tema->getNombre(),
                    'cantidad' => $cantidad,
                    'porcentaje' => $porcentaje,
                ];
            }
        }

        // Preparar información de respuestas para el listado de preguntas
        $estadoPreguntas = [];
        for ($i = 0; $i < count($preguntasIds); $i++) {
            $preguntaId = $preguntasIds[$i];
            $tieneRespuesta = isset($respuestas[$preguntaId]);
            $esCorrecta = null;
            
            // En modo estudio, verificar si la respuesta es correcta
            if ($modoEstudio && $tieneRespuesta) {
                // Usar el mapa de preguntas pre-cargadas si está disponible, sino cargar individualmente
                if ($preguntasMap !== null && isset($preguntasMap[$preguntaId])) {
                    $preguntaParaComparar = $preguntasMap[$preguntaId];
                } else {
                    // Fallback: cargar individualmente (solo para exámenes semanales)
                    if ($esMunicipal) {
                        $preguntaParaComparar = $this->preguntaMunicipalRepository->find($preguntaId);
                    } else {
                        $preguntaParaComparar = $this->preguntaRepository->find($preguntaId);
                    }
                }
                
                if ($preguntaParaComparar) {
                    $respuestaAlumno = $respuestas[$preguntaId];
                    // Normalizar respuestas para comparación consistente
                    $respuestaCorrectaNormalizada = strtoupper(trim($preguntaParaComparar->getRespuestaCorrecta() ?? ''));
                    $respuestaAlumnoNormalizada = strtoupper(trim($respuestaAlumno));
                    $esCorrecta = ($respuestaCorrectaNormalizada === $respuestaAlumnoNormalizada);
                }
            }
            
            $estadoPreguntas[$i + 1] = [
                'numero' => $i + 1,
                'tieneRespuesta' => $tieneRespuesta,
                'esActual' => ($i + 1) === $numero,
                'esCorrecta' => $esCorrecta, // null = sin respuesta, true = correcta, false = incorrecta
            ];
        }
        
        // Obtener tiempo restante de la sesión si existe (viene de un borrador)
        $tiempoRestante = $session->get('examen_tiempo_restante');
        if ($tiempoRestante) {
            $config['tiempo_restante'] = $tiempoRestante;
            $session->remove('examen_tiempo_restante'); // Limpiar después de usarlo
        }
        
        // Obtener tiempo de inicio del examen desde la sesión (si existe)
        // Si no existe, será null y el JavaScript lo manejará
        $tiempoInicioSesion = $session->get('examen_tiempo_inicio');

        $examenSemanal = null;
        $examenSemanalId = (int) ($config['examen_semanal_id'] ?? 0);
        if ($examenSemanalId > 0) {
            $examenSemanal = $this->entityManager->getRepository(\App\Entity\ExamenSemanal::class)->find($examenSemanalId);
        }

        return $this->render('examen/pregunta.html.twig', [
            'pregunta' => $pregunta,
            'examenSemanal' => $examenSemanal,
            'numero' => $numero,
            'total' => count($preguntasIds),
            'preguntasIds' => $preguntasIds,
            'respuestaActual' => $respuestaActual,
            'esUltima' => $esUltima,
            'esPrimera' => $esPrimera,
            'temas' => $esMunicipal ? [] : $this->temaRepository->findBy(['id' => $config['temas'] ?? []]),
            'esMunicipal' => $esMunicipal,
            'porcentajesPorTema' => $porcentajesPorTema,
            'porcentajesRiesgoPorTema' => $porcentajesRiesgoPorTema,
            'preguntaMarcadaComoRiesgo' => $preguntaMarcadaComoRiesgo,
            'estadoPreguntas' => $estadoPreguntas,
            'config' => $config,
            'modoEstudio' => $modoEstudio,
            'preguntaBloqueada' => $preguntaBloqueada,
            'respuestaCorrecta' => $respuestaCorrecta,
            'retroalimentacion' => $retroalimentacion,
            'tiempoInicioSesion' => $tiempoInicioSesion,
        ]);
    }

    /**
     * @param list<array{pregunta: Pregunta|PreguntaMunicipal, respuestaAlumno: mixed, esCorrecta: ?bool}> $preguntas
     * @return array{flashcards: array<int, \App\Entity\Flashcard>, sugeridas: array<int, array{anverso: string, reverso: string}>}
     */
    private function datosFlashcard(array $preguntas, bool $municipal, FlashcardTexto $textos, FlashcardRepository $repositorio, mixed $usuario): array
    {
        if (!$usuario instanceof User) {
            return ['flashcards' => [], 'sugeridas' => []];
        }

        $ids = [];
        $sugeridas = [];
        foreach ($preguntas as $item) {
            $pregunta = $item['pregunta'] ?? null;
            if (!$pregunta instanceof Pregunta && !$pregunta instanceof PreguntaMunicipal) {
                continue;
            }
            $id = $pregunta->getId();
            if ($id === null) {
                continue;
            }
            $ids[] = $id;
            $sugeridas[$id] = [
                'anverso' => $textos->anverso($pregunta),
                'reverso' => $textos->reverso($pregunta),
            ];
        }

        return [
            'flashcards' => $repositorio->indexadasPorPregunta($usuario, $ids, $municipal),
            'sugeridas' => $sugeridas,
        ];
    }

    /**
     * @param list<int|string> $ids
     * @return array<int, Pregunta|PreguntaMunicipal>
     */
    private function cargarPreguntasPorId(array $ids, bool $municipal): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        if ($municipal) {
            $lista = $this->preguntaMunicipalRepository->createQueryBuilder('p')
                ->leftJoin('p.temaMunicipal', 'tm')->addSelect('tm')
                ->leftJoin('tm.municipio', 'tmm')->addSelect('tmm')
                ->andWhere('p.id IN (:ids)')
                ->setParameter('ids', $ids)
                ->getQuery()
                ->getResult();
        } else {
            $lista = $this->preguntaRepository->createQueryBuilder('p')
                ->leftJoin('p.tema', 't')->addSelect('t')
                ->leftJoin('p.ley', 'l')->addSelect('l')
                ->leftJoin('p.articulo', 'a')->addSelect('a')
                ->leftJoin('a.ley', 'al')->addSelect('al')
                ->andWhere('p.id IN (:ids)')
                ->setParameter('ids', $ids)
                ->getQuery()
                ->getResult();
        }

        $mapa = [];
        foreach ($lista as $pregunta) {
            if ($pregunta->getId() !== null) {
                $mapa[$pregunta->getId()] = $pregunta;
            }
        }

        return $mapa;
    }

    #[Route('/resultado', name: 'app_examen_resultado', methods: ['GET'])]
    public function resultado(SessionInterface $session, BloquesTemario $bloquesTemario, FlashcardTexto $flashcardTexto, FlashcardRepository $flashcardRepository): Response
    {
        $preguntasIds = $session->get('examen_preguntas', []);
        $respuestas = $session->get('examen_respuestas', []);
        $config = $session->get('examen_config', []);
        $preguntasRiesgo = $session->get('examen_preguntas_riesgo', []);
        
        // Debug: verificar qué se está leyendo de la sesión
        // error_log('DEBUG pregunta_riesgo - Preguntas en riesgo: ' . json_encode($preguntasRiesgo));
        // error_log('DEBUG pregunta_riesgo - Total preguntas: ' . count($preguntasRiesgo));

        if (empty($preguntasIds)) {
            $this->addFlash('error', 'No hay un examen para corregir.');
            return $this->redirectToRoute('app_examen_iniciar');
        }

        // Obtener todas las preguntas
        $preguntas = [];
        $aciertos = 0;
        $errores = 0;
        $enBlanco = 0;
        $esMunicipal = $config['es_municipal'] ?? false;
        $mapaPreguntas = $this->cargarPreguntasPorId($preguntasIds, $esMunicipal);

        foreach ($preguntasIds as $preguntaId) {
            $pregunta = $mapaPreguntas[(int) $preguntaId] ?? null;
            if (!$pregunta) {
                continue;
            }

            $respuestaAlumno = $respuestas[$preguntaId] ?? null;
            
            // Si la pregunta está en blanco (null, vacío o solo espacios), no cuenta ni suma ni resta
            $respuestaAlumnoTrimmed = is_string($respuestaAlumno) ? trim($respuestaAlumno) : $respuestaAlumno;
            if ($respuestaAlumno === null || $respuestaAlumno === '' || $respuestaAlumnoTrimmed === '') {
                $enBlanco++;
                $preguntas[] = [
                    'pregunta' => $pregunta,
                    'respuestaAlumno' => null,
                    'esCorrecta' => null, // null indica que está en blanco
                ];
                continue;
            }

            // Normalizar respuestas para comparación (mayúsculas y sin espacios)
            // Esto asegura consistencia con el resto del código
            $respuestaCorrectaNormalizada = strtoupper(trim($pregunta->getRespuestaCorrecta() ?? ''));
            $respuestaAlumnoNormalizada = strtoupper(trim($respuestaAlumno));
            
            // Solo evaluar si hay respuesta
            $esCorrecta = ($respuestaCorrectaNormalizada === $respuestaAlumnoNormalizada);

            if ($esCorrecta) {
                $aciertos++;
            } else {
                $errores++;
            }

            $preguntas[] = [
                'pregunta' => $pregunta,
                'respuestaAlumno' => $respuestaAlumno,
                'esCorrecta' => $esCorrecta,
            ];
        }

        $total = count($preguntasIds);
        $nota = $this->calculoNota->notaExamen($aciertos, $errores, $total);

        // Guardar examen en BD
        $examen = new Examen();
        $examen->setUsuario($this->getUser());
        $examen->setDificultad($config['dificultad']);
        $examen->setNumeroPreguntas($config['numero_preguntas']);
        $examen->setFecha(new \DateTime());
        $examen->setNota((string) $nota);
        $examen->setAciertos($aciertos);
        $examen->setErrores($errores);
        $examen->setEnBlanco($enBlanco);
        $examen->setRespuestas($respuestas);
        $examen->setPreguntasIds($preguntasIds);

        // Asociar con examen semanal si viene de uno
        $examenSemanal = null;
        if (isset($config['examen_semanal_id'])) {
            $examenSemanalRepository = $this->entityManager->getRepository(\App\Entity\ExamenSemanal::class);
            $examenSemanal = $examenSemanalRepository->createQueryBuilder('es')
                ->leftJoin('es.temasMunicipales', 'tm')
                ->addSelect('tm')
                ->leftJoin('es.temas', 't')
                ->addSelect('t')
                ->leftJoin('es.convocatoria', 'c')
                ->addSelect('c')
                ->where('es.id = :id')
                ->setParameter('id', $config['examen_semanal_id'])
                ->getQuery()
                ->getOneOrNullResult();
            
            if ($examenSemanal) {
                $examen->setExamenSemanal($examenSemanal);
            }
        }

        // Agregar temas o temas municipales
        $esMunicipal = $config['es_municipal'] ?? false;
        if ($esMunicipal) {
            // Verificar si es un examen de convocatoria
            $convocatoriaId = $config['convocatoria_id'] ?? null;
            if ($convocatoriaId !== null && $convocatoriaId > 0) {
                $convocatoria = $this->convocatoriaRepository->find($convocatoriaId);
                if ($convocatoria) {
                    $examen->setConvocatoria($convocatoria);
                }
            } else {
                // Solo establecer municipio si hay un municipio_id válido (no para exámenes de convocatoria)
                $municipioId = $config['municipio_id'] ?? null;
                if ($municipioId !== null && $municipioId > 0) {
                    $municipio = $this->municipioRepository->find($municipioId);
                    if ($municipio) {
                        $examen->setMunicipio($municipio);
                    }
                }
            }
            
            // Obtener temas municipales de la sesión o del examen semanal
            $temasMunicipalesIds = $config['temas_municipales'] ?? [];
            
            // Si viene de un examen semanal y no hay temas en la sesión, obtenerlos del examen semanal
            // Tanto para exámenes municipales como de convocatoria
            if ($examenSemanal && empty($temasMunicipalesIds) && ($examenSemanal->getMunicipio() || $examenSemanal->getConvocatoria())) {
                $temasMunicipalesIds = array_map(fn($t) => $t->getId(), $examenSemanal->getTemasMunicipales()->toArray());
            }
            
            // Si aún no hay temas, intentar extraerlos de las preguntas
            if (empty($temasMunicipalesIds)) {
                $temasMunicipalesIds = [];
                foreach ($preguntasIds as $preguntaId) {
                    $pregunta = $mapaPreguntas[(int) $preguntaId] ?? null;
                    if ($pregunta instanceof PreguntaMunicipal && $pregunta->getTemaMunicipal()) {
                        $temaId = $pregunta->getTemaMunicipal()->getId();
                        if (!in_array($temaId, $temasMunicipalesIds, true)) {
                            $temasMunicipalesIds[] = $temaId;
                        }
                    }
                }
            }
            
            if (!empty($temasMunicipalesIds)) {
                $temasMunicipales = $this->temaMunicipalRepository->findBy(['id' => $temasMunicipalesIds]);
                foreach ($temasMunicipales as $temaMunicipal) {
                    $examen->addTemasMunicipale($temaMunicipal);
                }
            }
        } else {
            // Para exámenes generales, obtener temas de la sesión o del examen semanal
            $temasIds = $config['temas'] ?? [];
            
            // Si viene de un examen semanal y no hay temas en la sesión, obtenerlos del examen semanal
            // Solo para exámenes generales (sin municipio ni convocatoria)
            if ($examenSemanal && empty($temasIds) && !$examenSemanal->getMunicipio() && !$examenSemanal->getConvocatoria()) {
                $temasIds = array_map(fn($t) => $t->getId(), $examenSemanal->getTemas()->toArray());
            }
            
            if (!empty($temasIds)) {
                $temas = $this->temaRepository->findBy(['id' => $temasIds]);
                foreach ($temas as $tema) {
                    $examen->addTema($tema);
                }
            }
        }

        $this->entityManager->persist($examen);
        $this->entityManager->flush();

        // Persistir preguntas de riesgo en batch
        // IMPORTANTE: Guardamos TODAS las preguntas marcadas como riesgo, incluso si NO tienen respuesta
        // porque pueden estar en blanco pero igual están marcadas como "me la juego"
        
        // Asegurar que $preguntasRiesgo sea un array válido
        if (!is_array($preguntasRiesgo)) {
            $preguntasRiesgo = [];
        }
        
        // Normalizar IDs a enteros y eliminar duplicados
        $preguntasRiesgo = array_values(array_unique(array_map('intval', $preguntasRiesgo)));
        
        if (!empty($preguntasRiesgo)) {
            $preguntasRiesgoData = [];
            foreach ($preguntasRiesgo as $preguntaId) {
                // Asegurar que el ID sea un entero
                $preguntaId = (int) $preguntaId;
                
                // Obtener si la pregunta fue acertada
                $respuestaAlumno = $respuestas[$preguntaId] ?? null;
                $esCorrecta = false;
                
                // Solo marcar como acertada si hay respuesta
                // Si está en blanco, $esCorrecta queda como false, pero IGUAL se guarda
                if ($respuestaAlumno !== null && $respuestaAlumno !== '') {
                    $preguntaTemp = $mapaPreguntas[$preguntaId] ?? null;

                    if ($preguntaTemp) {
                        $respuestaCorrecta = strtoupper(trim($preguntaTemp->getRespuestaCorrecta() ?? ''));
                        $respuestaAlumnoStr = strtoupper(trim($respuestaAlumno));
                        $esCorrecta = ($respuestaCorrecta === $respuestaAlumnoStr);
                    }
                }
                // IMPORTANTE: Incluso si no hay respuesta (está en blanco), se guarda con acertada=false
                
                // Agregar al array de datos - SIEMPRE se agrega, tenga o no respuesta
                $preguntasRiesgoData[$preguntaId] = [
                    'acertada' => $esCorrecta,
                ];
            }
            
            // Verificar que hay datos antes de persistir
            if (!empty($preguntasRiesgoData)) {
                try {
                    $this->preguntaRiesgoService->persistirPreguntasRiesgo($this->getUser(), $preguntasRiesgoData, $esMunicipal);
                } catch (\Exception $e) {
                    // Log error pero no fallar la operación principal
                    error_log('Error al persistir preguntas de riesgo: ' . $e->getMessage());
                    error_log('Stack trace: ' . $e->getTraceAsString());
                }
            }
        }

        // Eliminar borrador si existe
        $user = $this->getUser();
        $examenSemanalId = $config['examen_semanal_id'] ?? null;
        
        if ($examenSemanalId) {
            // Si es examen semanal, buscar por examen semanal
            $examenSemanal = $this->entityManager->getRepository(\App\Entity\ExamenSemanal::class)->find($examenSemanalId);
            if ($examenSemanal) {
                $borrador = $this->examenBorradorRepository->findOneByUsuarioAndExamenSemanal($user, $examenSemanal);
                if ($borrador) {
                    $this->entityManager->remove($borrador);
                    $this->entityManager->flush();
                }
            }
        } else {
            // Determinar tipo de examen
            $tipoExamen = 'general';
            if (isset($config['convocatoria_id'])) {
                $tipoExamen = 'convocatoria';
            } elseif (isset($config['municipio_id'])) {
                $tipoExamen = 'municipal';
            }
            
            // Buscar y eliminar borrador
            $borrador = $this->examenBorradorRepository->findOneByUsuarioAndTipo($user, $tipoExamen);
            if ($borrador) {
                $this->entityManager->remove($borrador);
                $this->entityManager->flush();
            }
        }

        // Recargar el examen con todas sus relaciones para asegurar que estén disponibles en el template
        $examen = $this->examenRepository->createQueryBuilder('e')
            ->leftJoin('e.convocatoria', 'c')
            ->addSelect('c')
            ->leftJoin('c.municipios', 'cm')
            ->addSelect('cm')
            ->leftJoin('e.municipio', 'm')
            ->addSelect('m')
            ->leftJoin('e.temasMunicipales', 'tm')
            ->addSelect('tm')
            ->leftJoin('e.temas', 't')
            ->addSelect('t')
            ->where('e.id = :id')
            ->setParameter('id', $examen->getId())
            ->getQuery()
            ->getOneOrNullResult();

        // Crear notificación para el profesor asignado
        try {
            $this->notificacionService->crearNotificacionExamen($examen);
        } catch (\Exception $e) {
            // Si hay error al crear la notificación, no fallar la operación principal
            // Solo loguear el error (en producción usar un logger)
            error_log('Error al crear notificación de examen: ' . $e->getMessage());
        }

        // Limpiar sesión
        $session->remove('examen_preguntas');
        $session->remove('examen_respuestas');
        $session->remove('examen_config');
        $session->remove('examen_pregunta_actual');
        $session->remove('examen_tiempo_inicio'); // Limpiar tiempo de inicio al finalizar

        $datosFlashcard = $this->datosFlashcard($preguntas, $esMunicipal, $flashcardTexto, $flashcardRepository, $this->getUser());

        return $this->render('examen/resultado.html.twig', [
            'examen' => $examen,
            'preguntas' => $preguntas,
            'nota' => $nota,
            'aciertos' => $aciertos,
            'errores' => $errores,
            'enBlanco' => $enBlanco,
            'total' => $total,
            'esMunicipal' => $esMunicipal,
            'bloques' => $esMunicipal ? [] : $bloquesTemario->resumir($preguntas),
            'flashcards' => $datosFlashcard['flashcards'],
            'sugeridas' => $datosFlashcard['sugeridas'],
        ]);
    }

    #[Route('/historial', name: 'app_examen_historial', methods: ['GET'])]
    public function historial(Request $request, TemaRepository $temaRepository, TemaMunicipalRepository $temaMunicipalRepository): Response
    {
        $user = $this->getUser();
        // Cargar exámenes con eager loading de examenSemanal para evitar N+1 queries
        $todosExamenes = $this->examenRepository->createQueryBuilder('e')
            ->leftJoin('e.examenSemanal', 'es')
            ->addSelect('es')
            ->leftJoin('es.municipio', 'esm')
            ->addSelect('esm')
            ->leftJoin('es.convocatoria', 'esc')
            ->addSelect('esc')
            ->where('e.usuario = :usuario')
            ->setParameter('usuario', $user)
            ->orderBy('e.fecha', 'DESC')
            ->getQuery()
            ->getResult();

        // Separar exámenes: temario general (sin convocatoria) y por convocatoria
        $examenesTemarioGeneral = [];
        $examenesPorConvocatoria = [];
        $examenesAgrupadosPorConvocatoria = [];
        
        foreach ($todosExamenes as $examen) {
            if ($examen->getConvocatoria()) {
                $examenesPorConvocatoria[] = $examen;
                $convocatoriaId = $examen->getConvocatoria()->getId();
                if (!isset($examenesAgrupadosPorConvocatoria[$convocatoriaId])) {
                    $examenesAgrupadosPorConvocatoria[$convocatoriaId] = [];
                }
                $examenesAgrupadosPorConvocatoria[$convocatoriaId][] = $examen;
            } else {
                $examenesTemarioGeneral[] = $examen;
            }
        }

        // Paginación para exámenes del temario general
        $itemsPerPageGeneral = 20;
        $pageGeneral = max(1, $request->query->getInt('page_general', 1));
        $totalItemsGeneral = count($examenesTemarioGeneral);
        $totalPagesGeneral = max(1, ceil($totalItemsGeneral / $itemsPerPageGeneral));
        $pageGeneral = min($pageGeneral, $totalPagesGeneral);
        
        // Obtener los items de la página actual
        $offsetGeneral = ($pageGeneral - 1) * $itemsPerPageGeneral;
        $examenesTemarioGeneralPaginated = array_slice($examenesTemarioGeneral, $offsetGeneral, $itemsPerPageGeneral);

        // Paginación para exámenes por convocatoria
        $itemsPerPageConvocatoria = 20;
        $examenesPaginatedPorConvocatoria = [];
        $paginacionPorConvocatoria = [];
        
        foreach ($examenesAgrupadosPorConvocatoria as $convocatoriaId => $examenesConvocatoria) {
            $pageKey = 'page_convocatoria_' . $convocatoriaId;
            $pageConvocatoria = max(1, $request->query->getInt($pageKey, 1));
            $totalItemsConvocatoria = count($examenesConvocatoria);
            $totalPagesConvocatoria = max(1, ceil($totalItemsConvocatoria / $itemsPerPageConvocatoria));
            $pageConvocatoria = min($pageConvocatoria, $totalPagesConvocatoria);
            
            $offsetConvocatoria = ($pageConvocatoria - 1) * $itemsPerPageConvocatoria;
            $examenesPaginatedPorConvocatoria[$convocatoriaId] = array_slice($examenesConvocatoria, $offsetConvocatoria, $itemsPerPageConvocatoria);
            
            $paginacionPorConvocatoria[$convocatoriaId] = [
                'currentPage' => $pageConvocatoria,
                'totalPages' => $totalPagesConvocatoria,
                'totalItems' => $totalItemsConvocatoria,
                'itemsPerPage' => $itemsPerPageConvocatoria,
            ];
        }

        // Obtener cantidad de exámenes para el ranking (por defecto 3)
        $cantidad = $request->query->getInt('cantidad', 3);
        if ($cantidad < 2) {
            $cantidad = 2;
        }

        // Obtener tema seleccionado para temario general (opcional)
        $temaId = $request->query->getInt('tema', 0);
        $tema = null;
        if ($temaId > 0) {
            $tema = $temaRepository->find($temaId);
        }

        // Obtener convocatoria y municipio seleccionados para filtrar
        $convocatoriaId = $request->query->getInt('convocatoria', 0);
        $convocatoriaSeleccionada = null;
        if ($convocatoriaId > 0) {
            $convocatoriaSeleccionada = $this->convocatoriaRepository->find($convocatoriaId);
        }

        $municipioId = $request->query->getInt('municipio', 0);
        $municipioSeleccionado = null;
        if ($municipioId > 0) {
            $municipioSeleccionado = $this->municipioRepository->find($municipioId);
        }

        // Obtener todos los temas activos para el filtro
        $temas = $temaRepository->findActivosOrderedById();

        // Obtener convocatorias activas del usuario
        $convocatorias = $this->convocatoriaRepository->findByUsuario($user);

        // Calcular rankings por dificultad (temario general - solo exámenes sin convocatoria)
        $rankings = [];
        $posicionesUsuario = [];
        $dificultades = ['facil', 'moderada', 'dificil'];
        
        foreach ($dificultades as $dificultad) {
            $ranking = $this->examenRepository->getRankingPorDificultad($dificultad, $cantidad, $tema);
            $rankings[$dificultad] = $ranking;
            $posicion = $this->examenRepository->getPosicionUsuario($user, $dificultad, $cantidad, $tema);
            $notaMedia = $this->examenRepository->getNotaMediaUsuario($user, $dificultad, $cantidad, $tema);
            $posicionesUsuario[$dificultad] = [
                'posicion' => $posicion,
                'notaMedia' => $notaMedia,
                'totalUsuarios' => count($ranking),
            ];
        }

        // Calcular rankings por convocatoria
        $rankingsPorConvocatoria = [];
        
        foreach ($convocatorias as $convocatoria) {
            // Si hay una convocatoria seleccionada y no es esta, saltarla
            if ($convocatoriaSeleccionada && $convocatoriaSeleccionada->getId() !== $convocatoria->getId()) {
                continue;
            }

            $municipiosConvocatoria = $convocatoria->getMunicipios()->toArray();
            
            $rankingsConvocatoria = [];
            $posicionesConvocatoria = [];
            
            foreach ($dificultades as $dificultad) {
                $ranking = $this->examenRepository->getRankingPorConvocatoriaYDificultad($convocatoria, $dificultad, $cantidad, $municipioSeleccionado);
                $rankingsConvocatoria[$dificultad] = $ranking;
                $posicion = $this->examenRepository->getPosicionUsuarioPorConvocatoria($user, $convocatoria, $dificultad, $cantidad, $municipioSeleccionado);
                $notaMedia = $this->examenRepository->getNotaMediaUsuarioPorConvocatoria($user, $convocatoria, $dificultad, $cantidad, $municipioSeleccionado);
                $posicionesConvocatoria[$dificultad] = [
                    'posicion' => $posicion,
                    'notaMedia' => $notaMedia,
                    'totalUsuarios' => count($ranking),
                ];
            }
            
            $rankingsPorConvocatoria[$convocatoria->getId()] = [
                'convocatoria' => $convocatoria,
                'rankings' => $rankingsConvocatoria,
                'posiciones' => $posicionesConvocatoria,
                'municipios' => $municipiosConvocatoria,
            ];
        }

        return $this->render('examen/historial.html.twig', [
            'examenesTemarioGeneral' => $examenesTemarioGeneralPaginated,
            'examenesPorConvocatoria' => $examenesPorConvocatoria,
            'examenesPaginatedPorConvocatoria' => $examenesPaginatedPorConvocatoria,
            'paginacionPorConvocatoria' => $paginacionPorConvocatoria,
            'rankings' => $rankings,
            'posicionesUsuario' => $posicionesUsuario,
            'rankingsPorConvocatoria' => $rankingsPorConvocatoria,
            'cantidad' => $cantidad,
            'usuarioActual' => $user,
            'temas' => $temas,
            'temaSeleccionado' => $tema,
            'convocatorias' => $convocatorias,
            'convocatoriaSeleccionada' => $convocatoriaSeleccionada,
            'municipioSeleccionado' => $municipioSeleccionado,
            // Datos de paginación para temario general
            'currentPageGeneral' => $pageGeneral,
            'totalPagesGeneral' => $totalPagesGeneral,
            'totalItemsGeneral' => $totalItemsGeneral,
            'itemsPerPageGeneral' => $itemsPerPageGeneral,
            // Información del grupo (siempre null para historial normal)
            'grupo' => null,
            'esHistorialGrupo' => false,
            'alumnosGrupo' => [],
        ]);
    }

    #[Route('/historial-grupo', name: 'app_examen_historial_grupo', methods: ['GET'])]
    public function historialGrupo(Request $request, TemaRepository $temaRepository, TemaMunicipalRepository $temaMunicipalRepository): Response
    {
        $user = $this->getUser();
        
        // Verificar que el usuario pertenece a algún grupo
        $gruposUsuario = $user->getGrupos();
        if ($gruposUsuario->isEmpty()) {
            $this->addFlash('error', 'No perteneces a ningún grupo.');
            return $this->redirectToRoute('app_examen_historial', [], Response::HTTP_SEE_OTHER);
        }
        
        // Usar el primer grupo (en el futuro se podría permitir seleccionar)
        $grupo = $gruposUsuario->first();
        $alumnosGrupo = $grupo->getAlumnos()->toArray();
        
        // Obtener todos los exámenes de los alumnos del grupo
        $alumnosIds = array_map(fn($alumno) => $alumno->getId(), $alumnosGrupo);
        $todosExamenes = $this->examenRepository->createQueryBuilder('e')
            ->where('e.usuario IN (:alumnosIds)')
            ->setParameter('alumnosIds', $alumnosIds)
            ->orderBy('e.fecha', 'DESC')
            ->getQuery()
            ->getResult();

        // Separar exámenes: temario general (sin convocatoria) y por convocatoria
        $examenesTemarioGeneral = [];
        $examenesPorConvocatoria = [];
        $examenesAgrupadosPorConvocatoria = [];
        
        foreach ($todosExamenes as $examen) {
            if ($examen->getConvocatoria()) {
                $examenesPorConvocatoria[] = $examen;
                $convocatoriaId = $examen->getConvocatoria()->getId();
                if (!isset($examenesAgrupadosPorConvocatoria[$convocatoriaId])) {
                    $examenesAgrupadosPorConvocatoria[$convocatoriaId] = [];
                }
                $examenesAgrupadosPorConvocatoria[$convocatoriaId][] = $examen;
            } else {
                $examenesTemarioGeneral[] = $examen;
            }
        }

        // Paginación para exámenes del temario general
        $itemsPerPageGeneral = 20;
        $pageGeneral = max(1, $request->query->getInt('page_general', 1));
        $totalItemsGeneral = count($examenesTemarioGeneral);
        $totalPagesGeneral = max(1, ceil($totalItemsGeneral / $itemsPerPageGeneral));
        $pageGeneral = min($pageGeneral, $totalPagesGeneral);
        
        // Obtener los items de la página actual
        $offsetGeneral = ($pageGeneral - 1) * $itemsPerPageGeneral;
        $examenesTemarioGeneralPaginated = array_slice($examenesTemarioGeneral, $offsetGeneral, $itemsPerPageGeneral);

        // Paginación para exámenes por convocatoria
        $itemsPerPageConvocatoria = 20;
        $examenesPaginatedPorConvocatoria = [];
        $paginacionPorConvocatoria = [];
        
        foreach ($examenesAgrupadosPorConvocatoria as $convocatoriaId => $examenesConvocatoria) {
            $pageKey = 'page_convocatoria_' . $convocatoriaId;
            $pageConvocatoria = max(1, $request->query->getInt($pageKey, 1));
            $totalItemsConvocatoria = count($examenesConvocatoria);
            $totalPagesConvocatoria = max(1, ceil($totalItemsConvocatoria / $itemsPerPageConvocatoria));
            $pageConvocatoria = min($pageConvocatoria, $totalPagesConvocatoria);
            
            $offsetConvocatoria = ($pageConvocatoria - 1) * $itemsPerPageConvocatoria;
            $examenesPaginatedPorConvocatoria[$convocatoriaId] = array_slice($examenesConvocatoria, $offsetConvocatoria, $itemsPerPageConvocatoria);
            
            $paginacionPorConvocatoria[$convocatoriaId] = [
                'currentPage' => $pageConvocatoria,
                'totalPages' => $totalPagesConvocatoria,
                'totalItems' => $totalItemsConvocatoria,
                'itemsPerPage' => $itemsPerPageConvocatoria,
            ];
        }

        // Obtener cantidad de exámenes para el ranking (por defecto 3)
        $cantidad = $request->query->getInt('cantidad', 3);
        if ($cantidad < 2) {
            $cantidad = 2;
        }

        // Obtener tema seleccionado para temario general (opcional)
        $temaId = $request->query->getInt('tema', 0);
        $tema = null;
        if ($temaId > 0) {
            $tema = $temaRepository->find($temaId);
        }

        // Obtener convocatoria y municipio seleccionados para filtrar
        $convocatoriaId = $request->query->getInt('convocatoria', 0);
        $convocatoriaSeleccionada = null;
        if ($convocatoriaId > 0) {
            $convocatoriaSeleccionada = $this->convocatoriaRepository->find($convocatoriaId);
        }

        $municipioId = $request->query->getInt('municipio', 0);
        $municipioSeleccionado = null;
        if ($municipioId > 0) {
            $municipioSeleccionado = $this->municipioRepository->find($municipioId);
        }

        // Obtener todos los temas activos para el filtro
        $temas = $temaRepository->findActivosOrderedById();

        // Obtener convocatorias activas de los alumnos del grupo
        $convocatorias = [];
        foreach ($alumnosGrupo as $alumno) {
            $convocatoriasAlumno = $this->convocatoriaRepository->findByUsuario($alumno);
            foreach ($convocatoriasAlumno as $conv) {
                if (!in_array($conv, $convocatorias, true)) {
                    $convocatorias[] = $conv;
                }
            }
        }

        // Calcular rankings por dificultad solo para alumnos del grupo
        $rankings = [];
        $posicionesUsuario = [];
        $dificultades = ['facil', 'moderada', 'dificil'];
        
        // Para el ranking del grupo, calcular solo con los alumnos del grupo
        foreach ($dificultades as $dificultad) {
            $rankingGrupo = [];
            foreach ($alumnosGrupo as $alumno) {
                $notaMedia = $this->examenRepository->getNotaMediaUsuario($alumno, $dificultad, $cantidad, $tema);
                if ($notaMedia !== null) {
                    // Contar cuántos exámenes tiene realmente
                    $qb = $this->examenRepository->createQueryBuilder('e')
                        ->where('e.usuario = :usuario')
                        ->andWhere('e.dificultad = :dificultad')
                        ->andWhere('e.municipio IS NULL')
                        ->setParameter('usuario', $alumno)
                        ->setParameter('dificultad', $dificultad);
                    
                    if ($tema !== null) {
                        $qb->innerJoin('e.temas', 't')
                           ->andWhere('t.id = :temaId')
                           ->setParameter('temaId', $tema->getId())
                           ->groupBy('e.id')
                           ->having('COUNT(t.id) = 1');
                    }
                    
                    $examenesReales = $qb->orderBy('e.fecha', 'DESC')
                        ->setMaxResults($cantidad)
                        ->getQuery()
                        ->getResult();
                    
                    // Filtrar en PHP para asegurar que solo sean exámenes íntegramente del tema
                    if ($tema !== null) {
                        $examenesReales = array_filter($examenesReales, function($examen) use ($tema) {
                            return $examen->getTemas()->count() === 1 && $examen->getTemas()->contains($tema);
                        });
                    }
                    
                    $rankingGrupo[] = [
                        'usuario' => $alumno,
                        'notaMedia' => $notaMedia,
                        'cantidadExamenes' => count($examenesReales),
                    ];
                }
            }
            
            // Ordenar por nota media descendente
            usort($rankingGrupo, function($a, $b) {
                return $b['notaMedia'] <=> $a['notaMedia'];
            });
            
            $rankings[$dificultad] = $rankingGrupo;
            
            // Encontrar posición del usuario actual
            $posicion = null;
            foreach ($rankingGrupo as $index => $entry) {
                if ($entry['usuario']->getId() === $user->getId()) {
                    $posicion = $index + 1;
                    break;
                }
            }
            
            $notaMedia = $this->examenRepository->getNotaMediaUsuario($user, $dificultad, $cantidad, $tema);
            $posicionesUsuario[$dificultad] = [
                'posicion' => $posicion,
                'notaMedia' => $notaMedia,
                'totalUsuarios' => count($rankingGrupo),
            ];
        }

        // Calcular rankings por convocatoria solo para alumnos del grupo
        $rankingsPorConvocatoria = [];
        
        foreach ($convocatorias as $convocatoria) {
            // Si hay una convocatoria seleccionada y no es esta, saltarla
            if ($convocatoriaSeleccionada && $convocatoriaSeleccionada->getId() !== $convocatoria->getId()) {
                continue;
            }

            $municipiosConvocatoria = $convocatoria->getMunicipios()->toArray();
            
            $rankingsConvocatoria = [];
            $posicionesConvocatoria = [];
            
            foreach ($dificultades as $dificultad) {
                // Obtener ranking completo y filtrar solo alumnos del grupo
                $rankingCompleto = $this->examenRepository->getRankingPorConvocatoriaYDificultad($convocatoria, $dificultad, $cantidad, $municipioSeleccionado);
                $rankingGrupo = array_filter($rankingCompleto, function($entry) use ($alumnosIds) {
                    return in_array($entry['usuario']->getId(), $alumnosIds);
                });
                $rankingGrupo = array_values($rankingGrupo);
                
                $rankingsConvocatoria[$dificultad] = $rankingGrupo;
                
                // Encontrar posición del usuario actual
                $posicion = null;
                foreach ($rankingGrupo as $index => $entry) {
                    if ($entry['usuario']->getId() === $user->getId()) {
                        $posicion = $index + 1;
                        break;
                    }
                }
                
                $notaMedia = $this->examenRepository->getNotaMediaUsuarioPorConvocatoria($user, $convocatoria, $dificultad, $cantidad, $municipioSeleccionado);
                $posicionesConvocatoria[$dificultad] = [
                    'posicion' => $posicion,
                    'notaMedia' => $notaMedia,
                    'totalUsuarios' => count($rankingGrupo),
                ];
            }
            
            $rankingsPorConvocatoria[$convocatoria->getId()] = [
                'convocatoria' => $convocatoria,
                'rankings' => $rankingsConvocatoria,
                'posiciones' => $posicionesConvocatoria,
                'municipios' => $municipiosConvocatoria,
            ];
        }

        return $this->render('examen/historial.html.twig', [
            'examenesTemarioGeneral' => $examenesTemarioGeneralPaginated,
            'examenesPorConvocatoria' => $examenesPorConvocatoria,
            'examenesPaginatedPorConvocatoria' => $examenesPaginatedPorConvocatoria,
            'paginacionPorConvocatoria' => $paginacionPorConvocatoria,
            'rankings' => $rankings,
            'posicionesUsuario' => $posicionesUsuario,
            'rankingsPorConvocatoria' => $rankingsPorConvocatoria,
            'cantidad' => $cantidad,
            'usuarioActual' => $user,
            'temas' => $temas,
            'temaSeleccionado' => $tema,
            'convocatorias' => $convocatorias,
            'convocatoriaSeleccionada' => $convocatoriaSeleccionada,
            'municipioSeleccionado' => $municipioSeleccionado,
            // Datos de paginación para temario general
            'currentPageGeneral' => $pageGeneral,
            'totalPagesGeneral' => $totalPagesGeneral,
            'totalItemsGeneral' => $totalItemsGeneral,
            'itemsPerPageGeneral' => $itemsPerPageGeneral,
            // Información del grupo
            'grupo' => $grupo,
            'esHistorialGrupo' => true,
            'alumnosGrupo' => $alumnosGrupo,
        ]);
    }

    #[Route('/profesor', name: 'app_examen_profesor', methods: ['GET'])]
    #[IsGranted('ROLE_PROFESOR')]
    public function profesor(Request $request, UserRepository $userRepository, TemaRepository $temaRepository, \App\Repository\GrupoRepository $grupoRepository): Response
    {
        $usuarioActual = $this->getUser();
        $esAdmin = $this->isGranted('ROLE_ADMIN');
        $alumnosIds = [];
        
        // Si es admin, puede ver todos los alumnos (no filtrar por alumnos asignados)
        // Si no es admin, obtener solo los alumnos asignados al profesor
        if (!$esAdmin) {
            $alumnosIds = array_map(function($alumno) {
                return $alumno->getId();
            }, $usuarioActual->getAlumnos()->toArray());
            
            if (empty($alumnosIds)) {
                // Si no tiene alumnos asignados, usar un ID que no existe para que no muestre nada
                $alumnosIds = [-1];
            }
        }
        
        // Obtener parámetros del request - SOLO si existen en la URL
        $usuarioId = null;
        $usuarioIdParam = $request->query->get('usuario');
        if ($usuarioIdParam !== null && $usuarioIdParam !== '') {
            $usuarioId = (int)$usuarioIdParam;
            if ($usuarioId <= 0) {
                $usuarioId = null;
            }
        }
        
        // Obtener dificultad SOLO si existe en la URL y es válida
        $dificultad = null;
        $dificultadParam = $request->query->get('dificultad');
        
        // Solo procesar si el parámetro existe y no está vacío
        if ($dificultadParam !== null && $dificultadParam !== '') {
            $dificultadParam = trim((string)$dificultadParam);
            // Solo aceptar valores exactos válidos
            if ($dificultadParam === 'facil') {
                $dificultad = 'facil';
            } elseif ($dificultadParam === 'moderada') {
                $dificultad = 'moderada';
            } elseif ($dificultadParam === 'dificil') {
                $dificultad = 'dificil';
            }
            // Si no es ninguno de los valores válidos, $dificultad permanece null
        }
        
        // Asegurar explícitamente que $dificultad sea null si no hay parámetro válido
        if ($dificultad !== 'facil' && $dificultad !== 'moderada' && $dificultad !== 'dificil') {
            $dificultad = null;
        }
        
        $tema = null;
        $temaIdParam = $request->query->get('tema');
        if ($temaIdParam !== null && $temaIdParam !== '') {
            $temaId = (int)$temaIdParam;
            if ($temaId > 0) {
                $tema = $temaRepository->find($temaId);
            }
        }
        
        // Obtener parámetro de grupo
        $grupoId = null;
        $grupoIdParam = $request->query->get('grupo');
        if ($grupoIdParam !== null && $grupoIdParam !== '') {
            $grupoId = (int)$grupoIdParam;
            if ($grupoId <= 0) {
                $grupoId = null;
            }
        }
        
        $grupo = null;
        $alumnosGrupoIds = [];
        if ($grupoId !== null && $grupoId > 0) {
            $grupo = $grupoRepository->find($grupoId);
            if ($grupo) {
                // Obtener IDs de alumnos del grupo
                $alumnosGrupoIds = array_map(function($alumno) {
                    return $alumno->getId();
                }, $grupo->getAlumnos()->toArray());
                
                // Si no es admin, verificar que el grupo contiene alumnos asignados al profesor
                if (!$esAdmin && !empty($alumnosIds)) {
                    $alumnosGrupoIds = array_intersect($alumnosGrupoIds, $alumnosIds);
                }
            }
        }
        
        // Obtener parámetros para el ranking
        $tipoRanking = $request->query->get('tipo_ranking', 'general'); // 'general' o 'convocatoria'
        $convocatoriaIdParam = $request->query->get('convocatoria_ranking');
        $convocatoriaRankingId = ($convocatoriaIdParam !== null && $convocatoriaIdParam !== '') ? (int)$convocatoriaIdParam : null;
        $convocatoriaRanking = null;
        if ($convocatoriaRankingId !== null && $convocatoriaRankingId > 0) {
            $convocatoriaRanking = $this->convocatoriaRepository->find($convocatoriaRankingId);
        }
        
        // Obtener convocatorias disponibles para el filtro de ranking
        $convocatoriasDisponibles = [];
        if ($esAdmin) {
            $convocatoriasDisponibles = $this->convocatoriaRepository->findActivasOrderedByNombre();
        } else {
            // Para profesores, obtener convocatorias de sus alumnos
            $convocatoriasAlumnos = [];
            foreach ($usuarioActual->getAlumnos() as $alumno) {
                foreach ($alumno->getConvocatorias() as $conv) {
                    if ($conv->isActivo() && !in_array($conv, $convocatoriasAlumnos)) {
                        $convocatoriasAlumnos[] = $conv;
                    }
                }
            }
            $convocatoriasDisponibles = $convocatoriasAlumnos;
        }
        
        // Obtener todos los temas activos para el filtro
        $temas = $temaRepository->findActivosOrderedById();
        
        if ($esAdmin) {
            $gruposDisponibles = $grupoRepository->createQueryBuilder('g')
                ->orderBy('g.nombre', 'ASC')
                ->getQuery()
                ->getResult();
        } elseif (!empty($alumnosIds) && $alumnosIds !== [-1]) {
            $gruposDisponibles = $grupoRepository->createQueryBuilder('g')
                ->innerJoin('g.alumnos', 'a')
                ->where('a.id IN (:alumnosIds)')
                ->setParameter('alumnosIds', $alumnosIds)
                ->orderBy('g.nombre', 'ASC')
                ->distinct()
                ->getQuery()
                ->getResult();
        } else {
            $gruposDisponibles = [];
        }

        $alumnosPorGrupo = [];
        if ($gruposDisponibles !== []) {
            $filasGrupos = $grupoRepository->createQueryBuilder('g')
                ->select('g.id AS id, COUNT(a.id) AS total')
                ->leftJoin('g.alumnos', 'a')
                ->where('g.id IN (:ids)')
                ->groupBy('g.id')
                ->setParameter('ids', array_map(static fn ($grupo) => $grupo->getId(), $gruposDisponibles))
                ->getQuery()
                ->getArrayResult();
            foreach ($filasGrupos as $fila) {
                $alumnosPorGrupo[(int) $fila['id']] = (int) $fila['total'];
            }
        }
        
        // Query para exámenes generales (sin municipio)
        $qbGeneral = $this->examenRepository->createQueryBuilder('e')
            ->join('e.usuario', 'u')
            ->addSelect('u')  // Cargar explícitamente el usuario para que esté disponible después del caché
            ->leftJoin('e.examenSemanal', 'es')
            ->addSelect('es')
            ->where('e.municipio IS NULL')
            ->orderBy('e.fecha', 'DESC');
        
        // Query para exámenes municipales
        $qbMunicipal = $this->examenRepository->createQueryBuilder('e')
            ->join('e.usuario', 'u')
            ->addSelect('u')
            ->leftJoin('e.examenSemanal', 'es')
            ->addSelect('es')
            ->leftJoin('e.municipio', 'm')
            ->addSelect('m')
            ->where('e.municipio IS NOT NULL')
            ->orderBy('e.fecha', 'DESC');
        
        // Filtrar por alumnos asignados si no es admin
        if (!$esAdmin && !empty($alumnosIds)) {
            $qbGeneral->andWhere('u.id IN (:alumnosIds)')
                      ->setParameter('alumnosIds', $alumnosIds);
            $qbMunicipal->andWhere('u.id IN (:alumnosIds)')
                        ->setParameter('alumnosIds', $alumnosIds);
        }
        
        // Filtrar por grupo si está seleccionado
        if (!empty($alumnosGrupoIds)) {
            $qbGeneral->andWhere('u.id IN (:alumnosGrupoIds)')
                      ->setParameter('alumnosGrupoIds', $alumnosGrupoIds);
            $qbMunicipal->andWhere('u.id IN (:alumnosGrupoIds)')
                        ->setParameter('alumnosGrupoIds', $alumnosGrupoIds);
        } elseif ($grupoId !== null && $grupoId > 0 && empty($alumnosGrupoIds)) {
            // Si se selecciona un grupo pero no tiene alumnos (o no tiene alumnos asignados al profesor), no mostrar nada
            $qbGeneral->andWhere('1 = 0');
            $qbMunicipal->andWhere('1 = 0');
        }
        
        if ($usuarioId !== null && $usuarioId > 0) {
            // Verificar que el usuario seleccionado está en los alumnos asignados (si no es admin)
            if (!$esAdmin && !in_array($usuarioId, $alumnosIds)) {
                $this->addFlash('error', 'No tienes acceso a los exámenes de ese alumno.');
                return $this->redirectToRoute('app_examen_profesor', [], Response::HTTP_SEE_OTHER);
            }
            $usuarioEntity = $userRepository->find($usuarioId);
            if ($usuarioEntity) {
                $qbGeneral->andWhere('e.usuario = :usuario')
                           ->setParameter('usuario', $usuarioEntity);
                $qbMunicipal->andWhere('e.usuario = :usuario')
                            ->setParameter('usuario', $usuarioEntity);
            }
        }
        
        if ($dificultad && in_array($dificultad, ['facil', 'moderada', 'dificil'])) {
            $qbGeneral->andWhere('e.dificultad = :dificultad')
                       ->setParameter('dificultad', $dificultad);
            $qbMunicipal->andWhere('e.dificultad = :dificultad')
                        ->setParameter('dificultad', $dificultad);
        }
        
        // Solo exámenes íntegros de ese tema, sin traer la colección de temas
        if ($tema !== null) {
            $qbGeneral->andWhere('SIZE(e.temas) = 1')
                      ->andWhere(':tema MEMBER OF e.temas')
                      ->setParameter('tema', $tema);
        }

        $itemsPerPage = 20;
        $pageGeneralParam = $request->query->get('page_general');
        $pageGeneral = ($pageGeneralParam !== null && $pageGeneralParam !== '') ? max(1, (int) $pageGeneralParam) : 1;
        $pageMunicipalParam = $request->query->get('page_municipal');
        $pageMunicipal = ($pageMunicipalParam !== null && $pageMunicipalParam !== '') ? max(1, (int) $pageMunicipalParam) : 1;
        $pagePsicoParam = $request->query->get('page_psico');
        $pagePsico = ($pagePsicoParam !== null && $pagePsicoParam !== '') ? max(1, (int) $pagePsicoParam) : 1;

        [$examenesGeneralPaginated, $totalItemsGeneral, $totalPagesGeneral, $pageGeneral] = $this->paginarListadoExamenes($qbGeneral, $pageGeneral, $itemsPerPage);
        [$examenesMunicipalPaginated, $totalItemsMunicipal, $totalPagesMunicipal, $pageMunicipal] = $this->paginarListadoExamenes($qbMunicipal, $pageMunicipal, $itemsPerPage);
        
        // Obtener usuarios para el filtro (solo alumnos asignados si no es admin)
        // Si hay un grupo seleccionado, solo mostrar alumnos de ese grupo
        $idsParaFiltro = $alumnosIds;
        if (!empty($alumnosGrupoIds)) {
            // Si hay grupo seleccionado, usar solo los alumnos del grupo
            $idsParaFiltro = $alumnosGrupoIds;
        }
        
        if ($esAdmin) {
            if (!empty($alumnosGrupoIds)) {
                // Si es admin pero hay grupo seleccionado, filtrar por grupo
                $todosUsuarios = $userRepository->createQueryBuilder('u')
                    ->where('u.activo = :activo')
                    ->andWhere('u.id IN (:alumnosGrupoIds)')
                    ->setParameter('activo', true)
                    ->setParameter('alumnosGrupoIds', $alumnosGrupoIds)
                    ->orderBy('u.username', 'ASC')
                    ->getQuery()
                    ->getResult();
            } else {
                $todosUsuarios = $userRepository->createQueryBuilder('u')
                    ->where('u.activo = :activo')
                    ->setParameter('activo', true)
                    ->orderBy('u.username', 'ASC')
                    ->getQuery()
                    ->getResult();
            }
        } else {
            if (!empty($idsParaFiltro)) {
                $todosUsuarios = $userRepository->createQueryBuilder('u')
                    ->where('u.activo = :activo')
                    ->andWhere('u.id IN (:idsParaFiltro)')
                    ->setParameter('activo', true)
                    ->setParameter('idsParaFiltro', $idsParaFiltro)
                    ->orderBy('u.username', 'ASC')
                    ->getQuery()
                    ->getResult();
            } else {
                $todosUsuarios = [];
            }
        }
        
        // Filtrar usuarios que no sean profesores o administradores
        $usuarios = array_filter($todosUsuarios, function($usuario) {
            $roles = $usuario->getRoles();
            return !in_array('ROLE_PROFESOR', $roles) && !in_array('ROLE_ADMIN', $roles);
        });
        
        // Obtener parámetros para el ranking (segunda vez, después de obtener usuarios)
        $tipoRanking = $request->query->get('tipo_ranking', 'general'); // 'general' o 'convocatoria'
        $convocatoriaIdParam = $request->query->get('convocatoria_ranking');
        $convocatoriaRankingId = ($convocatoriaIdParam !== null && $convocatoriaIdParam !== '') ? (int)$convocatoriaIdParam : null;
        $convocatoriaRanking = null;
        if ($convocatoriaRankingId !== null && $convocatoriaRankingId > 0) {
            $convocatoriaRanking = $this->convocatoriaRepository->find($convocatoriaRankingId);
        }
        
        // Obtener convocatorias disponibles para el filtro de ranking
        $convocatoriasDisponibles = [];
        if ($esAdmin) {
            $convocatoriasDisponibles = $this->convocatoriaRepository->findActivasOrderedByNombre();
        } else {
            // Para profesores, obtener convocatorias de sus alumnos
            $convocatoriasAlumnos = [];
            foreach ($usuarioActual->getAlumnos() as $alumno) {
                foreach ($alumno->getConvocatorias() as $conv) {
                    if ($conv->isActivo() && !in_array($conv, $convocatoriasAlumnos)) {
                        $convocatoriasAlumnos[] = $conv;
                    }
                }
            }
            $convocatoriasDisponibles = $convocatoriasAlumnos;
        }
        
        // Calcular rankings para las 3 dificultades siempre
        $rankings = [];
        $cantidadExamenesRanking = 10; // Últimos 10 exámenes para el ranking
        $dificultades = ['facil', 'moderada', 'dificil'];
        
        // Determinar qué alumnos incluir en el ranking
        // Si hay filtros específicos (grupo o alumno), usarlos; si no, usar todos los alumnos del profesor
        $alumnosParaRanking = null; // null significa "aplicar filtro por alumnos del profesor después"
        $hayFiltrosEspecificos = false;
        
        if (!empty($alumnosGrupoIds)) {
            // Si hay grupo seleccionado, usar solo alumnos del grupo
            $alumnosParaRanking = $alumnosGrupoIds;
            $hayFiltrosEspecificos = true;
        } elseif ($usuarioId !== null && $usuarioId > 0) {
            // Si hay alumno específico seleccionado, usar solo ese alumno
            $alumnosParaRanking = [$usuarioId];
            $hayFiltrosEspecificos = true;
        }
        // Si no hay filtros específicos, $alumnosParaRanking será null
        // y se aplicará el filtro por alumnos del profesor después (si no es admin)
        
        // Verificar y corregir $alumnosIds si es necesario
        // Asegurar que tenemos los alumnos correctos del profesor
        if (!$esAdmin) {
            // Obtener alumnos directamente de la relación
            $alumnosActuales = $usuarioActual->getAlumnos()->toArray();
            $alumnosIdsVerificados = array_map(function($alumno) {
                return $alumno->getId();
            }, $alumnosActuales);
            
            // Siempre usar los alumnos verificados para asegurar que tenemos los correctos
            if (!empty($alumnosIdsVerificados)) {
                $alumnosIds = $alumnosIdsVerificados;
            } elseif (empty($alumnosIds) || (count($alumnosIds) === 1 && $alumnosIds[0] === -1)) {
                // Si no hay alumnos, mantener el array vacío o con [-1]
                if (empty($alumnosIdsVerificados)) {
                    $alumnosIds = [-1];
                }
            }
        }
        
        // Calcular ranking para cada dificultad
        foreach ($dificultades as $dificultadRanking) {
            $rankingDificultad = [];
            
            if ($tipoRanking === 'convocatoria' && $convocatoriaRanking !== null) {
                // Ranking por convocatoria y dificultad
                $rankingCompleto = $this->examenRepository->getRankingPorConvocatoriaYDificultad(
                    $convocatoriaRanking,
                    $dificultadRanking,
                    $cantidadExamenesRanking
                );
                
                // Filtrar por alumnos del profesor/grupo
                if ($hayFiltrosEspecificos && $alumnosParaRanking !== null && !empty($alumnosParaRanking)) {
                    // Filtrar por filtros específicos (grupo o alumno)
                    $rankingDificultad = array_filter($rankingCompleto, function($entry) use ($alumnosParaRanking) {
                        return in_array($entry['usuario']->getId(), $alumnosParaRanking);
                    });
                    $rankingDificultad = array_values($rankingDificultad); // Reindexar
                } elseif (!$esAdmin && !empty($alumnosIds)) {
                    // Si no es admin y no hay filtros específicos, filtrar por todos los alumnos del profesor
                    $rankingDificultad = array_filter($rankingCompleto, function($entry) use ($alumnosIds) {
                        return in_array($entry['usuario']->getId(), $alumnosIds);
                    });
                    $rankingDificultad = array_values($rankingDificultad); // Reindexar
                } else {
                    // Admin sin filtros: mostrar todos
                    $rankingDificultad = $rankingCompleto;
                }
            } else {
                // Ranking por temario general y dificultad
                // Determinar qué alumnos incluir en el cálculo del ranking
                $alumnosParaCalcularRanking = null;
                if ($hayFiltrosEspecificos && $alumnosParaRanking !== null && !empty($alumnosParaRanking)) {
                    // Si hay filtros específicos, usar esos alumnos
                    $alumnosParaCalcularRanking = $alumnosParaRanking;
                } elseif (!$esAdmin && !empty($alumnosIds)) {
                    // Si no es admin, usar todos los alumnos del profesor
                    $alumnosParaCalcularRanking = $alumnosIds;
                }
                // Si es admin y no hay filtros, $alumnosParaCalcularRanking será null (todos los alumnos)
                
                // Calcular ranking solo para los alumnos especificados
                if ($alumnosParaCalcularRanking !== null && !empty($alumnosParaCalcularRanking)) {
                    // Calcular ranking solo para los alumnos del profesor/filtros
                    foreach ($alumnosParaCalcularRanking as $alumnoId) {
                        $alumno = $userRepository->find($alumnoId);
                        if (!$alumno) {
                            continue; // Saltar si el alumno no existe
                        }
                        
                        if (!$alumno->isActivo()) {
                            continue; // Saltar si el alumno no está activo
                        }
                        
                        // Verificar que no sea profesor o admin
                        $roles = $alumno->getRoles();
                        if (in_array('ROLE_PROFESOR', $roles) || in_array('ROLE_ADMIN', $roles)) {
                            continue;
                        }
                        
                        // Calcular nota media para esta dificultad
                        $notaMedia = $this->examenRepository->getNotaMediaUsuario(
                            $alumno,
                            $dificultadRanking,
                            $cantidadExamenesRanking,
                            $tema
                        );
                        
                        if ($notaMedia !== null) {
                            // Contar cuántos exámenes tiene realmente
                            $qb = $this->examenRepository->createQueryBuilder('e')
                                ->where('e.usuario = :usuario')
                                ->andWhere('e.dificultad = :dificultad')
                                ->andWhere('e.municipio IS NULL')
                                ->setParameter('usuario', $alumno)
                                ->setParameter('dificultad', $dificultadRanking);
                            
                            if ($tema !== null) {
                                $qb->innerJoin('e.temas', 't')
                                   ->andWhere('t.id = :temaId')
                                   ->setParameter('temaId', $tema->getId())
                                   ->groupBy('e.id')
                                   ->having('COUNT(t.id) = 1');
                            }
                            
                            $examenesReales = $qb->orderBy('e.fecha', 'DESC')
                                ->setMaxResults($cantidadExamenesRanking)
                                ->getQuery()
                                ->getResult();
                            
                            // Filtrar en PHP para asegurar que solo sean exámenes íntegramente del tema
                            if ($tema !== null) {
                                $examenesReales = array_filter($examenesReales, function($examen) use ($tema) {
                                    return $examen->getTemas()->count() === 1 && $examen->getTemas()->contains($tema);
                                });
                            }
                            
                            $rankingDificultad[] = [
                                'usuario' => $alumno,
                                'notaMedia' => $notaMedia,
                                'cantidadExamenes' => count($examenesReales),
                            ];
                        }
                    }
                    
                    // Ordenar por nota media descendente
                    usort($rankingDificultad, function($a, $b) {
                        if ($a['notaMedia'] == $b['notaMedia']) {
                            return 0;
                        }
                        return ($a['notaMedia'] > $b['notaMedia']) ? -1 : 1;
                    });
                } else {
                    // Admin sin filtros: usar el método completo que obtiene todos los alumnos
                    $rankingDificultad = $this->examenRepository->getRankingPorDificultad(
                        $dificultadRanking,
                        $cantidadExamenesRanking,
                        $tema
                    );
                }
            }
            
            $rankings[$dificultadRanking] = $rankingDificultad;
        }
        
        $qbPsico = $this->entityManager->getRepository(ExamenPsicotecnico::class)->createQueryBuilder('p')
            ->join('p.usuario', 'up')
            ->addSelect('up')
            ->leftJoin('p.examenSemanal', 'esp')
            ->addSelect('esp')
            ->orderBy('p.fecha', 'DESC');
        if (!$esAdmin && !empty($alumnosIds)) {
            $qbPsico->andWhere('up.id IN (:alumnosIds)')->setParameter('alumnosIds', $alumnosIds);
        }
        if (!empty($alumnosGrupoIds)) {
            $qbPsico->andWhere('up.id IN (:alumnosGrupoIds)')->setParameter('alumnosGrupoIds', $alumnosGrupoIds);
        } elseif ($grupoId !== null && $grupoId > 0 && empty($alumnosGrupoIds)) {
            $qbPsico->andWhere('1 = 0');
        }
        if ($usuarioId !== null && $usuarioId > 0) {
            $qbPsico->andWhere('up.id = :usuarioPsico')->setParameter('usuarioPsico', $usuarioId);
        }

        [$examenesPsicoPaginated, $totalItemsPsico, $totalPagesPsico, $pagePsico] = $this->paginarListadoExamenes($qbPsico, $pagePsico, $itemsPerPage, 'p');

        return $this->render('examen/profesor.html.twig', [
            'examenesGeneral' => $examenesGeneralPaginated,
            'examenesMunicipal' => $examenesMunicipalPaginated,
            'examenesPsicotecnico' => $examenesPsicoPaginated,
            'usuarios' => $usuarios,
            'temas' => $temas,
            'grupos' => $gruposDisponibles,
            'alumnosPorGrupo' => $alumnosPorGrupo,
            'convocatorias' => $convocatoriasDisponibles,
            'usuarioSeleccionado' => $usuarioId,
            'dificultadSeleccionada' => ($dificultad === 'facil' || $dificultad === 'moderada' || $dificultad === 'dificil') ? $dificultad : null,
            'temaSeleccionado' => $tema,
            'grupoSeleccionado' => $grupoId,
            'tipoRanking' => $tipoRanking,
            'convocatoriaRankingSeleccionada' => $convocatoriaRankingId !== null && $convocatoriaRankingId > 0 ? $convocatoriaRankingId : null,
            'rankings' => $rankings,
            'fechaCorteRanking' => $this->examenRepository->getFechaCorteRanking(),
            // Paginación general
            'currentPageGeneral' => $pageGeneral,
            'totalPagesGeneral' => $totalPagesGeneral,
            'totalItemsGeneral' => $totalItemsGeneral,
            'itemsPerPage' => $itemsPerPage,
            // Paginación municipal
            'currentPageMunicipal' => $pageMunicipal,
            'totalPagesMunicipal' => $totalPagesMunicipal,
            'totalItemsMunicipal' => $totalItemsMunicipal,
            'currentPagePsico' => $pagePsico,
            'totalPagesPsico' => $totalPagesPsico,
            'totalItemsPsico' => $totalItemsPsico,
        ]);
    }

    /**
     * @return array{0: list<object>, 1: int, 2: int, 3: int}
     */
    private function paginarListadoExamenes(\Doctrine\ORM\QueryBuilder $qb, int $page, int $itemsPerPage, string $alias = 'e'): array
    {
        $countQb = clone $qb;
        $countQb->resetDQLPart('orderBy');
        $countQb->select(sprintf('COUNT(DISTINCT %s.id)', $alias));
        $total = (int) $countQb->getQuery()->getSingleScalarResult();

        $totalPages = max(1, (int) ceil($total / $itemsPerPage));
        $page = min(max(1, $page), $totalPages);

        $examenes = $qb
            ->setFirstResult(($page - 1) * $itemsPerPage)
            ->setMaxResults($itemsPerPage)
            ->getQuery()
            ->getResult();

        return [$examenes, $total, $totalPages, $page];
    }

    #[Route('/profesor/reset-ranking', name: 'app_examen_profesor_reset_ranking', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function resetRanking(
        Request $request,
        \App\Repository\ConfiguracionRankingRepository $configuracionRankingRepository,
        ?\Psr\Cache\CacheItemPoolInterface $cache = null
    ): Response {
        if (!$this->isCsrfTokenValid('reset_ranking', $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            return $this->redirectToRoute('app_examen_profesor');
        }

        $accion = (string) $request->request->get('accion', 'establecer');
        $fechaCorteEstablecida = null;

        if ($accion === 'quitar') {
            $configuracionRankingRepository->establecerFechaCorte(null);
            $this->addFlash('success', 'Se ha restaurado el ranking histórico completo (sin fecha de corte).');
        } else {
            $fechaStr = trim((string) $request->request->get('fecha_corte', ''));
            if ($fechaStr === '') {
                $this->addFlash('error', 'Debes indicar una fecha de corte.');
                return $this->redirectToRoute('app_examen_profesor');
            }

            $fecha = \DateTime::createFromFormat('Y-m-d', $fechaStr);
            if ($fecha === false) {
                $this->addFlash('error', 'Fecha de corte no válida.');
                return $this->redirectToRoute('app_examen_profesor');
            }

            $fecha->setTime(0, 0, 0);
            $configuracionRankingRepository->establecerFechaCorte($fecha);
            $fechaCorteEstablecida = $fecha;
            $this->addFlash(
                'success',
                sprintf(
                    'Rankings reiniciados: solo cuentan exámenes y partidas de juego desde el %s (incluido). El historial de exámenes no se borra.',
                    $fecha->format('d/m/Y')
                )
            );
        }

        // Invalidar caches comunes de ranking (las claves con sufijo de corte se regeneran solas)
        if ($cache) {
            $dificultades = ['facil', 'moderada', 'dificil'];
            $cantidades = [3, 5, 10, 20];
            $sufijos = ['sin_corte'];
            if ($fechaCorteEstablecida !== null) {
                $sufijos[] = 'corte_' . $fechaCorteEstablecida->format('Ymd');
            }
            foreach ($dificultades as $dificultad) {
                foreach ($cantidades as $cantidad) {
                    $cache->deleteItem("ranking_dificultad_{$dificultad}_{$cantidad}_all");
                    foreach ($sufijos as $sufijo) {
                        $cache->deleteItem("ranking_dificultad_{$dificultad}_{$cantidad}_all_{$sufijo}");
                    }
                }
            }
        }

        return $this->redirectToRoute('app_examen_profesor');
    }

    #[Route('/detalle/{id}', name: 'app_examen_detalle', methods: ['GET'])]
    public function detalle(Examen $examen, BloquesTemario $bloquesTemario, FlashcardTexto $flashcardTexto, FlashcardRepository $flashcardRepository): Response
    {
        // Cargar explícitamente los temas municipales y temas generales
        $examen = $this->examenRepository->createQueryBuilder('e')
            ->leftJoin('e.temasMunicipales', 'tm')
            ->addSelect('tm')
            ->leftJoin('tm.municipio', 'tmm')
            ->addSelect('tmm')
            ->leftJoin('e.temas', 't')
            ->addSelect('t')
            ->leftJoin('e.municipio', 'm')
            ->addSelect('m')
            ->leftJoin('e.convocatoria', 'c')
            ->addSelect('c')
            ->leftJoin('c.municipios', 'cm')
            ->addSelect('cm')
            ->where('e.id = :id')
            ->setParameter('id', $examen->getId())
            ->getQuery()
            ->getOneOrNullResult();
        
        if (!$examen) {
            throw $this->createNotFoundException('Examen no encontrado');
        }
        
        $usuarioActual = $this->getUser();
        $esAdmin = $this->isGranted('ROLE_ADMIN');
        $esProfesor = $this->isGranted('ROLE_PROFESOR') || $esAdmin;
        
        // Verificar que el examen pertenece al usuario actual o que es profesor
        if ($examen->getUsuario() !== $usuarioActual && !$esProfesor) {
            throw $this->createAccessDeniedException();
        }
        
        // Si es profesor (pero no admin), verificar que el alumno está asignado
        // o que este usuario creó el examen semanal del que sale el intento.
        if ($esProfesor && !$esAdmin && $examen->getUsuario() !== $usuarioActual) {
            $alumnosIds = array_map(function($alumno) {
                return $alumno->getId();
            }, $usuarioActual->getAlumnos()->toArray());

            $creadorSemanalId = $examen->getExamenSemanal()?->getCreadoPor()?->getId();
            $esCreadorSemanal = $usuarioActual instanceof User
                && $creadorSemanalId !== null
                && $creadorSemanalId === $usuarioActual->getId();
            
            if (!in_array($examen->getUsuario()->getId(), $alumnosIds, true) && !$esCreadorSemanal) {
                throw $this->createAccessDeniedException('No tienes acceso a los exámenes de ese alumno.');
            }
        }

        $preguntas = [];
        $respuestas = $examen->getRespuestas();
        $preguntasIds = $examen->getPreguntasIds() ?? [];
        $esMunicipal = $examen->getMunicipio() !== null;
        $esConvocatoria = $examen->getConvocatoria() !== null;
        $mapaPreguntas = $this->cargarPreguntasPorId($preguntasIds, $esMunicipal || $esConvocatoria);

        foreach ($preguntasIds as $preguntaId) {
            $pregunta = $mapaPreguntas[(int) $preguntaId] ?? null;
            if ($pregunta) {
                $respuestaAlumno = $respuestas[$preguntaId] ?? null;
                
                // Si la pregunta está en blanco (null o vacío), esCorrecta será null
                if ($respuestaAlumno === null || $respuestaAlumno === '') {
                    $esCorrecta = null;
                } else {
                    // Normalizar ambas respuestas para comparación (trim y uppercase)
                    $respuestaAlumnoNormalizada = strtoupper(trim($respuestaAlumno));
                    $respuestaCorrectaNormalizada = strtoupper(trim($pregunta->getRespuestaCorrecta() ?? ''));
                    $esCorrecta = ($respuestaAlumnoNormalizada === $respuestaCorrectaNormalizada);
                }
                
                $preguntas[] = [
                    'pregunta' => $pregunta,
                    'respuestaAlumno' => $respuestaAlumno,
                    'esCorrecta' => $esCorrecta,
                ];
            }
        }

        $datosFlashcard = ['flashcards' => [], 'sugeridas' => []];
        if ($usuarioActual instanceof User && $examen->getUsuario()?->getId() === $usuarioActual->getId()) {
            $datosFlashcard = $this->datosFlashcard(
                $preguntas,
                $esMunicipal || $esConvocatoria,
                $flashcardTexto,
                $flashcardRepository,
                $usuarioActual,
            );
        }

        return $this->render('examen/detalle.html.twig', [
            'examen' => $examen,
            'preguntas' => $preguntas,
            'esMunicipal' => $esMunicipal,
            'esConvocatoria' => $esConvocatoria,
            'bloques' => ($esMunicipal || $esConvocatoria) ? [] : $bloquesTemario->resumir($preguntas),
            'flashcards' => $datosFlashcard['flashcards'],
            'sugeridas' => $datosFlashcard['sugeridas'],
        ]);
    }

    /**
     * Selecciona preguntas asegurándose de que no haya dos preguntas del mismo artículo
     * 
     * @param array $preguntas Array de preguntas disponibles
     * @param int $cantidad Cantidad de preguntas a seleccionar
     * @return array Array de preguntas seleccionadas sin repetir artículos
     */
    /**
     * Distribuir preguntas según porcentajes configurados por tema
     */
    private function distribuirPreguntasPorPorcentajes(array $preguntas, array $temas, int $cantidadTotal): array
    {
        // Obtener configuraciones de porcentajes
        $configuraciones = $this->configuracionExamenRepository->findByTemas($temas);
        
        // Agrupar preguntas por tema
        $preguntasPorTema = [];
        foreach ($preguntas as $pregunta) {
            $temaId = $pregunta->getTema()->getId();
            if (!isset($preguntasPorTema[$temaId])) {
                $preguntasPorTema[$temaId] = [];
            }
            $preguntasPorTema[$temaId][] = $pregunta;
        }
        
        // Calcular cuántas preguntas por tema según porcentajes
        $distribucionPorTema = [];
        $totalTemas = count($temas);
        $temasConPorcentaje = [];
        $porcentajesTemas = [];
        
        // Primero, calcular porcentajes y cantidades esperadas
        foreach ($temas as $tema) {
            $temaId = $tema->getId();
            $porcentaje = $this->configuracionExamenService->obtenerPorcentajeParaTema($configuraciones, $temaId, $totalTemas);
            $porcentajesTemas[$temaId] = $porcentaje;
            
            // Si el tema tiene porcentaje > 0 y hay preguntas disponibles, debe tener al menos 1 pregunta
            if ($porcentaje > 0 && isset($preguntasPorTema[$temaId]) && count($preguntasPorTema[$temaId]) > 0) {
                $temasConPorcentaje[] = $temaId;
                // Calcular cantidad ideal basada en porcentaje
                $cantidadIdeal = ($porcentaje / 100) * $cantidadTotal;
                // Asegurar mínimo de 1 pregunta
                $cantidadParaTema = max(1, (int) round($cantidadIdeal));
            } else {
                $cantidadParaTema = 0;
            }
            
            $distribucionPorTema[$temaId] = $cantidadParaTema;
        }
        
        // Ajustar distribución para que se acerque lo más posible a los porcentajes
        $sumaDistribucion = array_sum($distribucionPorTema);
        $diferencia = $cantidadTotal - $sumaDistribucion;
        
        if ($diferencia != 0) {
            // Crear lista de temas con su diferencia respecto al porcentaje ideal
            $temasAjustables = [];
            foreach ($temasConPorcentaje as $temaId) {
                $porcentaje = $porcentajesTemas[$temaId];
                $cantidadIdeal = ($porcentaje / 100) * $cantidadTotal;
                $cantidadActual = $distribucionPorTema[$temaId];
                $preguntasDisponibles = count($preguntasPorTema[$temaId] ?? []);
                
                $temasAjustables[] = [
                    'temaId' => $temaId,
                    'porcentaje' => $porcentaje,
                    'cantidadIdeal' => $cantidadIdeal,
                    'cantidadActual' => $cantidadActual,
                    'diferencia' => $cantidadIdeal - $cantidadActual,
                    'preguntasDisponibles' => $preguntasDisponibles,
                ];
            }
            
            if ($diferencia > 0) {
                // Faltan preguntas: asignar a temas que están por debajo de su porcentaje ideal
                // Ordenar por diferencia (mayor diferencia primero = más lejos del ideal)
                usort($temasAjustables, function($a, $b) {
                    return $b['diferencia'] <=> $a['diferencia'];
                });
                
                foreach ($temasAjustables as $temaAjustable) {
                    if ($diferencia <= 0) break;
                    $temaId = $temaAjustable['temaId'];
                    if ($temaAjustable['preguntasDisponibles'] > $distribucionPorTema[$temaId]) {
                        $distribucionPorTema[$temaId]++;
                        $diferencia--;
                    }
                }
                
                // Si aún faltan, distribuir equitativamente
                while ($diferencia > 0) {
                    $asignado = false;
                    foreach ($temasAjustables as $temaAjustable) {
                        if ($diferencia <= 0) break;
                        $temaId = $temaAjustable['temaId'];
                        if ($temaAjustable['preguntasDisponibles'] > $distribucionPorTema[$temaId]) {
                            $distribucionPorTema[$temaId]++;
                            $diferencia--;
                            $asignado = true;
                        }
                    }
                    if (!$asignado) break;
                }
            } else {
                // Sobran preguntas: quitar de temas que están por encima de su porcentaje ideal
                // Ordenar por diferencia negativa (menos diferencia = más por encima del ideal)
                usort($temasAjustables, function($a, $b) {
                    return $a['diferencia'] <=> $b['diferencia'];
                });
                
                while ($diferencia < 0) {
                    $quitado = false;
                    foreach ($temasAjustables as $temaAjustable) {
                        if ($diferencia >= 0) break;
                        $temaId = $temaAjustable['temaId'];
                        // No quitar si solo tiene 1 pregunta (mínimo garantizado)
                        if ($distribucionPorTema[$temaId] > 1) {
                            $distribucionPorTema[$temaId]--;
                            $diferencia++;
                            $quitado = true;
                        }
                    }
                    if (!$quitado) break;
                }
            }
        }
        
        // Seleccionar preguntas de cada tema según la distribución
        $preguntasSeleccionadas = [];
        $articulosUsados = [];
        $preguntasIdsUsadas = []; // Rastrear IDs de preguntas usadas para evitar duplicados exactos
        
        foreach ($distribucionPorTema as $temaId => $cantidad) {
            if ($cantidad <= 0 || !isset($preguntasPorTema[$temaId])) {
                continue;
            }
            
            // Mezclar preguntas del tema
            $preguntasTema = $preguntasPorTema[$temaId];
            shuffle($preguntasTema);
            
            // Seleccionar preguntas sin repetir artículos
            $preguntasSeleccionadasTema = [];
            foreach ($preguntasTema as $pregunta) {
                if (count($preguntasSeleccionadasTema) >= $cantidad) {
                    break;
                }
                
                $articuloId = null;
                if (method_exists($pregunta, 'getArticulo')) {
                    $articulo = $pregunta->getArticulo();
                    $articuloId = $articulo ? $articulo->getId() : null;
                }
                
                // Si el artículo ya fue usado, saltar esta pregunta
                if ($articuloId !== null && in_array($articuloId, $articulosUsados)) {
                    continue;
                }
                
                // Evitar repetir la misma pregunta
                if (in_array($pregunta->getId(), $preguntasIdsUsadas)) {
                    continue;
                }
                
                $preguntasSeleccionadasTema[] = $pregunta;
                $preguntasIdsUsadas[] = $pregunta->getId();
                
                // Marcar el artículo como usado
                if ($articuloId !== null) {
                    $articulosUsados[] = $articuloId;
                }
            }
            
            $preguntasSeleccionadas = array_merge($preguntasSeleccionadas, $preguntasSeleccionadasTema);
        }
        
        // Si no se alcanzó la cantidad total, completar con preguntas aleatorias
        // FASE 1: Intentar sin repetir artículos
        if (count($preguntasSeleccionadas) < $cantidadTotal) {
            $preguntasRestantes = array_filter($preguntas, function($p) use ($preguntasIdsUsadas) {
                return !in_array($p->getId(), $preguntasIdsUsadas);
            });
            shuffle($preguntasRestantes);
            
            $faltantes = $cantidadTotal - count($preguntasSeleccionadas);
            foreach ($preguntasRestantes as $pregunta) {
                if (count($preguntasSeleccionadas) >= $cantidadTotal) {
                    break;
                }
                
                $articuloId = null;
                if (method_exists($pregunta, 'getArticulo')) {
                    $articulo = $pregunta->getArticulo();
                    $articuloId = $articulo ? $articulo->getId() : null;
                }
                
                // Intentar sin repetir artículos
                if ($articuloId === null || !in_array($articuloId, $articulosUsados)) {
                    $preguntasSeleccionadas[] = $pregunta;
                    $preguntasIdsUsadas[] = $pregunta->getId();
                    if ($articuloId !== null) {
                        $articulosUsados[] = $articuloId;
                    }
                }
            }
        }
        
        // FASE 2: Si aún faltan preguntas, permitir repetir artículos (pero no la misma pregunta)
        if (count($preguntasSeleccionadas) < $cantidadTotal) {
            $preguntasRestantes = array_filter($preguntas, function($p) use ($preguntasIdsUsadas) {
                return !in_array($p->getId(), $preguntasIdsUsadas);
            });
            shuffle($preguntasRestantes);
            
            foreach ($preguntasRestantes as $pregunta) {
                if (count($preguntasSeleccionadas) >= $cantidadTotal) {
                    break;
                }
                
                // Solo verificar que no sea la misma pregunta (ya permitimos repetir artículo)
                if (!in_array($pregunta->getId(), $preguntasIdsUsadas)) {
                    $preguntasSeleccionadas[] = $pregunta;
                    $preguntasIdsUsadas[] = $pregunta->getId();
                }
            }
        }
        
        // Asegurar que no se exceda el límite (por si acaso hay más preguntas de las solicitadas)
        if (count($preguntasSeleccionadas) > $cantidadTotal) {
            $preguntasSeleccionadas = array_slice($preguntasSeleccionadas, 0, $cantidadTotal);
        }
        
        // Mezclar todas las preguntas seleccionadas para que no estén agrupadas por tema
        shuffle($preguntasSeleccionadas);
        
        return $preguntasSeleccionadas;
    }

    private function seleccionarPreguntasSinRepetirArticulos(array $preguntas, int $cantidad): array
    {
        // FASE 1: Intentar seleccionar sin repetir artículos
        $preguntasSeleccionadas = [];
        $articulosUsados = [];
        $preguntasIdsUsadas = []; // Rastrear IDs de preguntas usadas para evitar duplicados exactos
        
        foreach ($preguntas as $pregunta) {
            // Si ya tenemos suficientes preguntas, parar
            if (count($preguntasSeleccionadas) >= $cantidad) {
                break;
            }
            
            // Solo verificar artículos si la pregunta tiene el método getArticulo()
            // (las preguntas municipales no tienen artículo)
            $articuloId = null;
            if (method_exists($pregunta, 'getArticulo')) {
                $articulo = $pregunta->getArticulo();
                $articuloId = $articulo ? $articulo->getId() : null;
            }
            
            // Evitar repetir artículo Y evitar repetir la misma pregunta
            if ($articuloId !== null && in_array($articuloId, $articulosUsados)) {
                continue;
            }
            
            // Evitar repetir la misma pregunta
            if (in_array($pregunta->getId(), $preguntasIdsUsadas)) {
                continue;
            }
            
            // Agregar la pregunta a las seleccionadas
            $preguntasSeleccionadas[] = $pregunta;
            $preguntasIdsUsadas[] = $pregunta->getId();
            
            // Marcar el artículo como usado
            if ($articuloId !== null) {
                $articulosUsados[] = $articuloId;
            }
        }
        
        // FASE 2: Si faltan preguntas, permitir repetir artículos (pero no la misma pregunta)
        if (count($preguntasSeleccionadas) < $cantidad) {
            $preguntasRestantes = array_filter($preguntas, function($p) use ($preguntasIdsUsadas) {
                return !in_array($p->getId(), $preguntasIdsUsadas);
            });
            shuffle($preguntasRestantes);
            
            foreach ($preguntasRestantes as $pregunta) {
                if (count($preguntasSeleccionadas) >= $cantidad) {
                    break;
                }
                
                // Solo verificar que no sea la misma pregunta (ya permitimos repetir artículo)
                if (!in_array($pregunta->getId(), $preguntasIdsUsadas)) {
                    $preguntasSeleccionadas[] = $pregunta;
                    $preguntasIdsUsadas[] = $pregunta->getId();
                }
            }
        }
        
        // IMPORTANTE: Si después de la Fase 2 aún no se alcanza la cantidad solicitada,
        // se devuelven todas las preguntas disponibles (aunque no llegue al número solicitado)
        // El controlador mostrará un mensaje informativo al usuario
        
        return $preguntasSeleccionadas;
    }

    /**
     * Guarda el examen actual en borrador
     */
    private function guardarBorrador(SessionInterface $session, $user, ?int $tiempoRestante = null, ?int $examenSemanalId = null): void
    {
        $preguntasIds = $session->get('examen_preguntas', []);
        $respuestas = $session->get('examen_respuestas', []);
        $config = $session->get('examen_config', []);
        $preguntaActual = $session->get('examen_pregunta_actual', 1);
        
        if (empty($preguntasIds)) {
            return;
        }
        
        // Siempre crear un nuevo borrador para permitir múltiples borradores
        $borrador = new ExamenBorrador();
        // Asegurar que el usuario esté gestionado por el EntityManager
        if (!$this->entityManager->contains($user)) {
            $user = $this->entityManager->getReference(User::class, $user->getId());
        }
        $borrador->setUsuario($user);
        
        // Si es examen semanal, buscar por examen semanal
        if ($examenSemanalId) {
            $examenSemanal = $this->entityManager->getRepository(\App\Entity\ExamenSemanal::class)->find($examenSemanalId);
            if ($examenSemanal) {
                $borrador->setTipoExamen('semanal');
                $borrador->setExamenSemanal($examenSemanal);
            } else {
                return; // No se encontró el examen semanal
            }
        } else {
            // Determinar tipo de examen
            $tipoExamen = 'general';
            if (isset($config['convocatoria_id'])) {
                $tipoExamen = 'convocatoria';
            } elseif (isset($config['municipio_id'])) {
                $tipoExamen = 'municipal';
            }
            
            $borrador->setTipoExamen($tipoExamen);
        }
        
        // Actualizar datos del borrador
        $borrador->setConfig($config);
        $borrador->setPreguntasIds($preguntasIds);
        $borrador->setRespuestas($respuestas);
        $borrador->setPreguntaActual($preguntaActual);
        $borrador->setTiempoRestante($tiempoRestante);
        $borrador->setFechaActualizacion(new \DateTime());
        
        $this->entityManager->persist($borrador);
        $this->entityManager->flush();
    }

    /**
     * Continúa un examen desde un borrador
     */
    #[Route('/continuar/{id}', name: 'app_examen_continuar', methods: ['GET'])]
    public function continuar(int $id, SessionInterface $session): Response
    {
        $user = $this->getUser();
        $borrador = $this->examenBorradorRepository->find($id);
        
        if (!$borrador || $borrador->getUsuario() !== $user) {
            $this->addFlash('error', 'Borrador no encontrado.');
            // Redirigir según el tipo de examen
            if ($borrador && $borrador->getTipoExamen() === 'plantilla') {
                return $this->redirectToRoute('app_examen_plantilla_iniciar');
            }
            if ($borrador && $borrador->getTipoExamen() === 'psicotecnico') {
                return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
            }
            return $this->redirectToRoute('app_examen_iniciar');
        }

        if ($borrador->getTipoExamen() === 'psicotecnico') {
            return $this->redirectToRoute('app_examen_psicotecnico_continuar', ['id' => $borrador->getId()]);
        }
        
        // Restaurar sesión desde el borrador
        $session->set('examen_preguntas', $borrador->getPreguntasIds());
        $session->set('examen_respuestas', $borrador->getRespuestas());
        $session->set('examen_config', $borrador->getConfig());
        $session->set('examen_pregunta_actual', $borrador->getPreguntaActual());
        $session->set('examen_tiempo_restante', $borrador->getTiempoRestante());
        
        // Redirigir a la pregunta actual
        return $this->redirectToRoute('app_examen_pregunta', ['numero' => $borrador->getPreguntaActual()]);
    }

    /**
     * Anula una respuesta mediante AJAX (sin recargar la página)
     */
    #[Route('/pregunta/{numero}/anular-respuesta', name: 'app_examen_anular_respuesta_ajax', methods: ['POST'])]
    public function anularRespuestaAjax(int $numero, Request $request, SessionInterface $session): Response
    {
        $user = $this->getUser();
        $preguntasIds = $session->get('examen_preguntas', []);
        $respuestas = $session->get('examen_respuestas', []);
        $config = $session->get('examen_config', []);
        
        if (empty($preguntasIds)) {
            return $this->json(['success' => false, 'error' => 'No hay un examen activo.'], 400);
        }
        
        $numero = max(1, min($numero, count($preguntasIds)));
        $indice = $numero - 1;
        
        if ($indice < 0 || $indice >= count($preguntasIds)) {
            return $this->json(['success' => false, 'error' => 'Pregunta no válida.'], 400);
        }
        
        $esMunicipal = $config['es_municipal'] ?? false;
        $modoEstudio = $config['modo_estudio'] ?? false;
        
        // Obtener la pregunta
        if ($esMunicipal) {
            $pregunta = $this->preguntaMunicipalRepository->find($preguntasIds[$indice]);
        } else {
            $pregunta = $this->preguntaRepository->find($preguntasIds[$indice]);
        }
        
        if (!$pregunta) {
            return $this->json(['success' => false, 'error' => 'Pregunta no encontrada.'], 404);
        }
        
        // Verificar que no esté en modo estudio
        if ($modoEstudio) {
            return $this->json(['success' => false, 'error' => 'No se puede anular respuesta en modo estudio.'], 403);
        }
        
        // Eliminar la respuesta de la sesión
        if (isset($respuestas[$pregunta->getId()])) {
            unset($respuestas[$pregunta->getId()]);
            $session->set('examen_respuestas', $respuestas);
        }
        
        return $this->json(['success' => true, 'message' => 'Respuesta anulada correctamente.']);
    }

    /**
     * Elimina un borrador
     */
    #[Route('/borrador/eliminar/{id}', name: 'app_examen_borrador_eliminar', methods: ['POST'])]
    public function eliminarBorrador(int $id, Request $request): Response
    {
        $user = $this->getUser();
        $borrador = $this->examenBorradorRepository->find($id);
        
        if (!$borrador || $borrador->getUsuario() !== $user) {
            $this->addFlash('error', 'Borrador no encontrado.');
            // Redirigir según el tipo de examen
            if ($borrador && $borrador->getTipoExamen() === 'plantilla') {
                return $this->redirectToRoute('app_examen_plantilla_iniciar');
            }
            if ($borrador && $borrador->getTipoExamen() === 'psicotecnico') {
                return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
            }
            return $this->redirectToRoute('app_examen_iniciar');
        }
        
        // Guardar el tipo de examen antes de eliminar para redirigir correctamente
        $tipoExamen = $borrador->getTipoExamen();
        
        // Verificar token CSRF
        $token = $request->request->get('_token');
        if (!$this->isCsrfTokenValid('delete_borrador_' . $id, $token)) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            // Redirigir según el tipo de examen
            if ($tipoExamen === 'plantilla') {
                return $this->redirectToRoute('app_examen_plantilla_iniciar');
            }
            if ($tipoExamen === 'psicotecnico') {
                return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
            }
            return $this->redirectToRoute('app_examen_iniciar');
        }
        
        $this->entityManager->remove($borrador);
        $this->entityManager->flush();
        
        $this->addFlash('success', 'Borrador eliminado correctamente.');
        
        // Redirigir según el tipo de examen
        if ($tipoExamen === 'plantilla') {
            return $this->redirectToRoute('app_examen_plantilla_iniciar');
        }
        if ($tipoExamen === 'psicotecnico') {
            return $this->redirectToRoute('app_examen_psicotecnico_iniciar');
        }
        return $this->redirectToRoute('app_examen_iniciar');
    }

    /**
     * Elimina un examen realizado
     */
    #[Route('/{id}/eliminar', name: 'app_examen_delete', methods: ['POST'])]
    public function delete(Examen $examen, Request $request): Response
    {
        $user = $this->getUser();
        $esAdmin = $this->isGranted('ROLE_ADMIN');
        $esProfesor = $this->isGranted('ROLE_PROFESOR');
        
        // Verificar permisos: el usuario puede eliminar su propio examen, o ser profesor/admin
        $puedeEliminar = false;
        
        if ($examen->getUsuario() === $user) {
            // El usuario puede eliminar su propio examen
            $puedeEliminar = true;
        } elseif ($esAdmin) {
            // Los administradores pueden eliminar cualquier examen
            $puedeEliminar = true;
        } elseif ($esProfesor) {
            // Los profesores pueden eliminar exámenes de sus alumnos asignados
            $alumnosIds = array_map(function($alumno) {
                return $alumno->getId();
            }, $user->getAlumnos()->toArray());
            
            if (in_array($examen->getUsuario()->getId(), $alumnosIds)) {
                $puedeEliminar = true;
            }
        }
        
        if (!$puedeEliminar) {
            $this->addFlash('error', 'No tienes permiso para eliminar este examen.');
            // Redirigir según el referer o a la página de profesor si viene de ahí
            $referer = $request->headers->get('referer');
            if ($referer && strpos($referer, '/examen/profesor') !== false) {
                return $this->redirectToRoute('app_examen_profesor');
            }
            return $this->redirectToRoute('app_examen_historial');
        }
        
        // Verificar token CSRF
        $token = $request->request->get('_token');
        if (!$this->isCsrfTokenValid('delete_examen_' . $examen->getId(), $token)) {
            $this->addFlash('error', 'Token de seguridad inválido.');
            $referer = $request->headers->get('referer');
            if ($referer && strpos($referer, '/examen/profesor') !== false) {
                return $this->redirectToRoute('app_examen_profesor');
            }
            return $this->redirectToRoute('app_examen_historial');
        }
        
        $this->entityManager->remove($examen);
        $this->entityManager->flush();
        
        $this->addFlash('success', 'Examen eliminado correctamente.');
        
        // Redirigir a la página anterior (historial, dashboard o profesor)
        $referer = $request->headers->get('referer');
        if ($referer && strpos($referer, '/examen/profesor') !== false) {
            return $this->redirectToRoute('app_examen_profesor');
        }
        if ($referer) {
            return $this->redirect($referer);
        }
        
        return $this->redirectToRoute('app_examen_historial');
    }

    /**
     * Muestra formulario para generar PDF de preguntas de riesgo
     */
    #[Route('/riesgo/pdf', name: 'app_examen_riesgo_pdf', methods: ['GET'])]
    public function riesgoPDF(): Response
    {
        $user = $this->getUser();
        
        // Obtener preguntas de riesgo del usuario (generales y municipales)
        $preguntasRiesgoGenerales = $this->preguntaRiesgoService->obtenerPreguntasMarcadasComoRiesgo($user, false);
        $preguntasRiesgoMunicipales = $this->preguntaRiesgoService->obtenerPreguntasMarcadasComoRiesgo($user, true);
        
        return $this->render('examen/riesgo_pdf.html.twig', [
            'preguntasRiesgoGenerales' => count($preguntasRiesgoGenerales),
            'preguntasRiesgoMunicipales' => count($preguntasRiesgoMunicipales),
        ]);
    }

    /**
     * Genera PDF de preguntas de riesgo
     */
    #[Route('/riesgo/pdf/generar', name: 'app_examen_riesgo_pdf_generar', methods: ['GET'])]
    public function generarPDFRiesgo(Request $request): Response
    {
        $user = $this->getUser();
        $tipoFiltro = $request->query->get('filtro', 'todas'); // 'acertadas', 'no_acertadas', 'todas'
        $esMunicipal = $request->query->getBoolean('municipal', false);
        
        // Obtener preguntas de riesgo del usuario
        $preguntasRiesgoIds = $this->preguntaRiesgoService->obtenerPreguntasMarcadasComoRiesgo($user, $esMunicipal);
        
        if (empty($preguntasRiesgoIds)) {
            $this->addFlash('error', 'No tienes preguntas marcadas como riesgo.');
            return $this->redirectToRoute('app_examen_riesgo_pdf');
        }
        
        // Obtener las preguntas completas
        if ($esMunicipal) {
            $preguntas = $this->preguntaMunicipalRepository->findByIds($preguntasRiesgoIds);
        } else {
            $preguntas = $this->preguntaRepository->findByIds($preguntasRiesgoIds);
        }
        
        // Filtrar según tipo de filtro (acertadas/no acertadas)
        if ($tipoFiltro !== 'todas') {
            $qb = $this->preguntaRiesgoRepository->createQueryBuilder('pr')
                ->where('pr.usuario = :usuario')
                ->setParameter('usuario', $user);
            
            if ($esMunicipal) {
                $qb->andWhere('pr.preguntaMunicipal IN (:preguntasIds)')
                   ->andWhere('pr.pregunta IS NULL')
                   ->setParameter('preguntasIds', $preguntasRiesgoIds);
            } else {
                $qb->andWhere('pr.pregunta IN (:preguntasIds)')
                   ->andWhere('pr.preguntaMunicipal IS NULL')
                   ->setParameter('preguntasIds', $preguntasRiesgoIds);
            }
            
            $acertada = $tipoFiltro === 'acertadas';
            $qb->andWhere('pr.acertada = :acertada')
               ->setParameter('acertada', $acertada);
            
            $preguntasRiesgo = $qb->getQuery()->getResult();
            
            $preguntasFiltradas = [];
            foreach ($preguntasRiesgo as $pr) {
                $pregunta = $esMunicipal ? $pr->getPreguntaMunicipal() : $pr->getPregunta();
                if ($pregunta) {
                    $preguntasFiltradas[] = $pregunta->getId();
                }
            }
            
            if (empty($preguntasFiltradas)) {
                $this->addFlash('error', 'No hay preguntas que coincidan con el filtro seleccionado.');
                return $this->redirectToRoute('app_examen_riesgo_pdf');
            }
            
            $preguntas = $esMunicipal 
                ? $this->preguntaMunicipalRepository->findByIds($preguntasFiltradas)
                : $this->preguntaRepository->findByIds($preguntasFiltradas);
        }
        
        // Generar HTML con las preguntas
        $html = $this->renderView('examen/pdf_riesgo_preguntas.html.twig', [
            'preguntas' => $preguntas,
            'esMunicipal' => $esMunicipal,
            'tipoFiltro' => $tipoFiltro,
            'usuario' => $user,
        ]);
        
        // Generar PDF usando dompdf
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', true);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        
        $filename = 'preguntas-riesgo-' . ($tipoFiltro === 'acertadas' ? 'acertadas' : ($tipoFiltro === 'no_acertadas' ? 'no-acertadas' : 'todas')) . '-' . date('Y-m-d') . '.pdf';
        
        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Genera PDF de plantilla de respuestas para preguntas de riesgo
     */
    #[Route('/riesgo/pdf/respuestas', name: 'app_examen_riesgo_pdf_respuestas', methods: ['GET'])]
    public function generarPDFRespuestasRiesgo(Request $request): Response
    {
        $user = $this->getUser();
        $tipoFiltro = $request->query->get('filtro', 'todas'); // 'acertadas', 'no_acertadas', 'todas'
        $esMunicipal = $request->query->getBoolean('municipal', false);
        
        // Obtener preguntas de riesgo del usuario
        $preguntasRiesgoIds = $this->preguntaRiesgoService->obtenerPreguntasMarcadasComoRiesgo($user, $esMunicipal);
        
        if (empty($preguntasRiesgoIds)) {
            $this->addFlash('error', 'No tienes preguntas marcadas como riesgo.');
            return $this->redirectToRoute('app_examen_riesgo_pdf');
        }
        
        // Obtener las preguntas completas
        if ($esMunicipal) {
            $preguntas = $this->preguntaMunicipalRepository->findByIds($preguntasRiesgoIds);
        } else {
            $preguntas = $this->preguntaRepository->findByIds($preguntasRiesgoIds);
        }
        
        // Filtrar según tipo de filtro (acertadas/no acertadas)
        if ($tipoFiltro !== 'todas') {
            $qb = $this->preguntaRiesgoRepository->createQueryBuilder('pr')
                ->where('pr.usuario = :usuario')
                ->setParameter('usuario', $user);
            
            if ($esMunicipal) {
                $qb->andWhere('pr.preguntaMunicipal IN (:preguntasIds)')
                   ->andWhere('pr.pregunta IS NULL')
                   ->setParameter('preguntasIds', $preguntasRiesgoIds);
            } else {
                $qb->andWhere('pr.pregunta IN (:preguntasIds)')
                   ->andWhere('pr.preguntaMunicipal IS NULL')
                   ->setParameter('preguntasIds', $preguntasRiesgoIds);
            }
            
            $acertada = $tipoFiltro === 'acertadas';
            $qb->andWhere('pr.acertada = :acertada')
               ->setParameter('acertada', $acertada);
            
            $preguntasRiesgo = $qb->getQuery()->getResult();
            
            $preguntasFiltradas = [];
            foreach ($preguntasRiesgo as $pr) {
                $pregunta = $esMunicipal ? $pr->getPreguntaMunicipal() : $pr->getPregunta();
                if ($pregunta) {
                    $preguntasFiltradas[] = $pregunta->getId();
                }
            }
            
            if (empty($preguntasFiltradas)) {
                $this->addFlash('error', 'No hay preguntas que coincidan con el filtro seleccionado.');
                return $this->redirectToRoute('app_examen_riesgo_pdf');
            }
            
            $preguntas = $esMunicipal 
                ? $this->preguntaMunicipalRepository->findByIds($preguntasFiltradas)
                : $this->preguntaRepository->findByIds($preguntasFiltradas);
        }
        
        // Generar HTML con las respuestas
        $html = $this->renderView('examen/pdf_riesgo_respuestas.html.twig', [
            'preguntas' => $preguntas,
            'esMunicipal' => $esMunicipal,
            'tipoFiltro' => $tipoFiltro,
            'usuario' => $user,
        ]);
        
        // Generar PDF usando dompdf
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', true);
        $options->set('isHtml5ParserEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        
        $filename = 'respuestas-riesgo-' . ($tipoFiltro === 'acertadas' ? 'acertadas' : ($tipoFiltro === 'no_acertadas' ? 'no-acertadas' : 'todas')) . '-' . date('Y-m-d') . '.pdf';
        
        return new Response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    private function markdownAHtml(?string $texto): ?string
    {
        if ($texto === null || trim($texto) === '') {
            return $texto;
        }

        return $this->container->get('twig')
            ->createTemplate('{{ texto|markdown }}')
            ->render(['texto' => $texto]);
    }

    /**
     * Deja solo las preguntas cuyo último intento contestado del alumno fue incorrecto.
     *
     * @param array<int, object> $preguntas
     * @return array<int, object>
     */
    private function filtrarPreguntasFalladas(array $preguntas, User $user, bool $esMunicipal): array
    {
        if ($preguntas === []) {
            return [];
        }

        $idsFalladas = array_flip($this->examenRepository->findIdsPreguntasFalladas($user, $esMunicipal));

        return array_values(array_filter(
            $preguntas,
            static fn ($pregunta) => isset($idsFalladas[$pregunta->getId()])
        ));
    }
}

