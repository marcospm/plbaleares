<?php

namespace App\Controller;

use App\Entity\Articulo;
use App\Entity\CategoriaOposicion;
use App\Entity\ExamenSemanal;
use App\Entity\Ley;
use App\Entity\Pregunta;
use App\Entity\User;
use App\Repository\ExamenSemanalRepository;
use App\Form\PreguntaType;
use App\Http\Consulta;
use App\Repository\PreguntaRepository;
use App\Repository\GrupoRepository;
use App\Repository\UserRepository;
use App\Repository\MensajePreguntaRepository;
use App\Repository\TemaRepository;
use App\Repository\LeyRepository;
use App\Repository\ArticuloRepository;
use App\Service\BloquePreguntasParser;
use App\Service\DificultadExamenService;
use App\Service\ExamenSemanalDesdePegado;
use App\Service\ExamenSemanalPdf;
use App\Service\PreguntasImpresion;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/pregunta')]
#[IsGranted('ROLE_PROFESOR')]
class PreguntaController extends AbstractController
{
    #[Route('/', name: 'app_pregunta_index', methods: ['GET'])]
    public function index(
        PreguntaRepository $preguntaRepository,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        Request $request
    ): Response {
        // Obtener parámetros de la query string
        $search = trim($request->query->get('search', ''));
        $temaId = Consulta::entero($request->query, 'tema');
        $leyId = Consulta::entero($request->query, 'ley');
        $dificultad = trim($request->query->get('dificultad', ''));
        $numeroArticulo = Consulta::entero($request->query, 'articulo');
        $mostrarDescartadas = $request->query->getBoolean('mostrar_descartadas', false);
        
        // Parámetros de paginación
        $itemsPerPage = 20; // Número de preguntas por página
        $page = max(1, $request->query->getInt('page', 1));

        // Obtener preguntas según el filtro de activas/descartadas
        if ($mostrarDescartadas) {
            // Mostrar todas las preguntas (activas y descartadas)
            $preguntas = $preguntaRepository->findAll();
        } else {
            // Por defecto, solo mostrar preguntas activas
            $preguntas = $preguntaRepository->findBy(['activo' => true]);
        }
        
        // Convertir a array indexado numéricamente
        $preguntas = array_values($preguntas);

        // Aplicar filtros secuencialmente
        if ($temaId > 0) {
            $preguntas = array_values(array_filter($preguntas, function($pregunta) use ($temaId) {
                $tema = $pregunta->getTema();
                return $tema !== null && (int)$tema->getId() === (int)$temaId;
            }));
        }

        if ($leyId > 0) {
            $preguntas = array_values(array_filter($preguntas, function($pregunta) use ($leyId) {
                $ley = $pregunta->getLey();
                return $ley !== null && (int)$ley->getId() === (int)$leyId;
            }));
        }

        if (!empty($dificultad)) {
            $preguntas = array_values(array_filter($preguntas, function($pregunta) use ($dificultad) {
                return $pregunta->getDificultad() === $dificultad;
            }));
        }

        if ($numeroArticulo > 0) {
            $preguntas = array_values(array_filter($preguntas, function($pregunta) use ($numeroArticulo) {
                return $pregunta->getArticulo() !== null && $pregunta->getArticulo()->getNumero() === $numeroArticulo;
            }));
        }

        if (!empty($search)) {
            $preguntas = array_values(array_filter($preguntas, function($pregunta) use ($search) {
                $textoMatch = stripos($pregunta->getTexto() ?? '', $search) !== false;
                $retroMatch = stripos($pregunta->getRetroalimentacion() ?? '', $search) !== false;
                return $textoMatch || $retroMatch;
            }));
        }

        // Calcular paginación
        $totalItems = count($preguntas);
        $totalPages = max(1, ceil($totalItems / $itemsPerPage));
        $page = min($page, $totalPages); // Asegurar que la página no exceda el total
        
        // Obtener los items de la página actual
        $offset = ($page - 1) * $itemsPerPage;
        $preguntasPaginated = array_slice($preguntas, $offset, $itemsPerPage);

        // Obtener listas para los filtros
        $temas = $temaRepository->findActivosDePolicia();
        $leyes = $leyRepository->findAll();

        return $this->render('pregunta/index.html.twig', [
            'preguntas' => $preguntasPaginated,
            'temas' => $temas,
            'leyes' => $leyes,
            'search' => $search,
            'temaSeleccionado' => $temaId,
            'leySeleccionada' => $leyId,
            'dificultadSeleccionada' => $dificultad,
            'numeroArticuloSeleccionado' => $numeroArticulo,
            'mostrarDescartadas' => $mostrarDescartadas,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'totalItems' => $totalItems,
            'itemsPerPage' => $itemsPerPage,
        ]);
    }

    #[Route('/new', name: 'app_pregunta_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $pregunta = new Pregunta();
        $form = $this->createForm(PreguntaType::class, $pregunta);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($pregunta);
            $entityManager->flush();

            $this->addFlash('success', 'Pregunta creada correctamente.');
            return $this->redirectToRoute('app_pregunta_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('pregunta/new.html.twig', [
            'pregunta' => $pregunta,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_pregunta_show', methods: ['GET'], requirements: ['id' => '\d+'], priority: -1)]
    public function show(
        Pregunta $pregunta, 
        Request $request,
        MensajePreguntaRepository $mensajePreguntaRepository
    ): Response {
        // Obtener parámetros de filtro de la query string
        $filtros = [];
        if ($request->query->get('search')) {
            $filtros['search'] = $request->query->get('search');
        }
        if (Consulta::entero($request->query, 'tema') > 0) {
            $filtros['tema'] = Consulta::entero($request->query, 'tema');
        }
        if (Consulta::entero($request->query, 'ley') > 0) {
            $filtros['ley'] = Consulta::entero($request->query, 'ley');
        }
        if ($request->query->get('dificultad')) {
            $filtros['dificultad'] = $request->query->get('dificultad');
        }
        if (Consulta::entero($request->query, 'articulo') > 0) {
            $filtros['articulo'] = Consulta::entero($request->query, 'articulo');
        }
        // Mantener la página actual
        $page = $request->query->getInt('page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        // Obtener mensajes de la pregunta
        $mensajes = $mensajePreguntaRepository->findMensajesPrincipales($pregunta);
        $totalMensajes = $mensajePreguntaRepository->countMensajesPrincipales($pregunta);

        return $this->render('pregunta/show.html.twig', [
            'pregunta' => $pregunta,
            'filtros' => $filtros,
            'mensajes' => $mensajes,
            'totalMensajes' => $totalMensajes,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_pregunta_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, Pregunta $pregunta, EntityManagerInterface $entityManager): Response
    {
        $form = $this->createForm(PreguntaType::class, $pregunta);
        $form->handleRequest($request);

        // Obtener parámetros de filtro de la query string o del request anterior
        $filtros = [];
        $search = $request->query->get('search') ?? $request->request->get('filtro_search');
        $tema = Consulta::entero($request->query, 'tema') ?: Consulta::entero($request->request, 'filtro_tema');
        $ley = Consulta::entero($request->query, 'ley') ?: Consulta::entero($request->request, 'filtro_ley');
        $dificultad = $request->query->get('dificultad') ?? $request->request->get('filtro_dificultad');
        $articulo = Consulta::entero($request->query, 'articulo') ?: Consulta::entero($request->request, 'filtro_articulo');
        
        if ($search) {
            $filtros['search'] = $search;
        }
        if ($tema > 0) {
            $filtros['tema'] = $tema;
        }
        if ($ley > 0) {
            $filtros['ley'] = $ley;
        }
        if ($dificultad) {
            $filtros['dificultad'] = $dificultad;
        }
        if ($articulo > 0) {
            $filtros['articulo'] = $articulo;
        }
        // Mantener la página actual
        $page = $request->query->getInt('page') ?: $request->request->getInt('filtro_page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'Pregunta actualizada correctamente.');
            return $this->redirectToRoute('app_pregunta_show', ['id' => $pregunta->getId()], Response::HTTP_SEE_OTHER);
        }

        return $this->render('pregunta/edit.html.twig', [
            'pregunta' => $pregunta,
            'form' => $form,
            'filtros' => $filtros,
        ]);
    }

    #[Route('/{id}/toggle-activo', name: 'app_pregunta_toggle_activo', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function toggleActivo(Pregunta $pregunta, EntityManagerInterface $entityManager, Request $request): Response
    {
        // Obtener parámetros de filtro de la query string
        $filtros = [];
        if ($request->query->get('search')) {
            $filtros['search'] = $request->query->get('search');
        }
        if (Consulta::entero($request->query, 'tema') > 0) {
            $filtros['tema'] = Consulta::entero($request->query, 'tema');
        }
        if (Consulta::entero($request->query, 'ley') > 0) {
            $filtros['ley'] = Consulta::entero($request->query, 'ley');
        }
        if ($request->query->get('dificultad')) {
            $filtros['dificultad'] = $request->query->get('dificultad');
        }
        if (Consulta::entero($request->query, 'articulo') > 0) {
            $filtros['articulo'] = Consulta::entero($request->query, 'articulo');
        }
        // Mantener la página actual
        $page = $request->query->getInt('page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        if ($this->isCsrfTokenValid('toggle'.$pregunta->getId(), $request->getPayload()->getString('_token'))) {
            $pregunta->setActivo(!$pregunta->isActivo());
            $entityManager->flush();

            $estado = $pregunta->isActivo() ? 'activada' : 'desactivada';
            $this->addFlash('success', "La pregunta ha sido {$estado} correctamente.");
        }

        return $this->redirectToRoute('app_pregunta_index', $filtros, Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'app_pregunta_delete', methods: ['POST'], requirements: ['id' => '\d+'], priority: -1)]
    public function delete(Request $request, Pregunta $pregunta, EntityManagerInterface $entityManager): Response
    {
        // Obtener parámetros de filtro de la query string
        $filtros = [];
        if ($request->query->get('search')) {
            $filtros['search'] = $request->query->get('search');
        }
        if (Consulta::entero($request->query, 'tema') > 0) {
            $filtros['tema'] = Consulta::entero($request->query, 'tema');
        }
        if (Consulta::entero($request->query, 'ley') > 0) {
            $filtros['ley'] = Consulta::entero($request->query, 'ley');
        }
        if ($request->query->get('dificultad')) {
            $filtros['dificultad'] = $request->query->get('dificultad');
        }
        if (Consulta::entero($request->query, 'articulo') > 0) {
            $filtros['articulo'] = Consulta::entero($request->query, 'articulo');
        }
        // Mantener la página actual
        $page = $request->query->getInt('page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        if ($this->isCsrfTokenValid('delete'.$pregunta->getId(), $request->getPayload()->get('_token'))) {
            $entityManager->remove($pregunta);
            $entityManager->flush();
            $this->addFlash('success', 'Pregunta eliminada correctamente.');
        }

        return $this->redirectToRoute('app_pregunta_index', $filtros, Response::HTTP_SEE_OTHER);
    }

    #[Route('/api/leyes-por-tema/{temaId}', name: 'app_pregunta_api_leyes_por_tema', methods: ['GET'], requirements: ['temaId' => '\d+'])]
    public function getLeyesPorTema(int $temaId, LeyRepository $leyRepository): JsonResponse
    {
        $tema = $leyRepository->getEntityManager()->getRepository(\App\Entity\Tema::class)->find($temaId);
        
        if (!$tema) {
            return new JsonResponse([], Response::HTTP_NOT_FOUND);
        }

        // Obtener todas las leyes relacionadas con este tema
        $leyes = $tema->getLeyes()->toArray();
        usort($leyes, static fn ($a, $b) => strcasecmp((string) $a->getNombre(), (string) $b->getNombre()));

        $leyesData = array_map(function($ley) {
            return [
                'id' => $ley->getId(),
                'nombre' => $ley->getNombre(),
                'activo' => $ley->isActivo(),
            ];
        }, $leyes);

        return new JsonResponse($leyesData);
    }

    #[Route('/api/articulos-por-ley/{leyId}', name: 'app_pregunta_api_articulos_por_ley', methods: ['GET'], requirements: ['leyId' => '\d+'])]
    public function getArticulosPorLey(int $leyId, ArticuloRepository $articuloRepository): JsonResponse
    {
        $ley = $articuloRepository->getEntityManager()->getRepository(\App\Entity\Ley::class)->find($leyId);
        
        if (!$ley) {
            return new JsonResponse([], Response::HTTP_NOT_FOUND);
        }

        // Obtener artículos activos de esta ley, ordenados por número
        $articulos = $articuloRepository->findActivosByLey($leyId);
        
        $articulosData = array_map(function($articulo) {
            $label = 'Art. ' . $articulo->getNumeroCompleto();
            if ($articulo->getNombre()) {
                $label .= ' - ' . $articulo->getNombre();
            }
            return [
                'id' => $articulo->getId(),
                'numero' => $articulo->getNumero(),
                'numeroCompleto' => $articulo->getNumeroCompleto(),
                'nombre' => $articulo->getNombre(),
                'label' => $label,
            ];
        }, $articulos);

        return new JsonResponse($articulosData);
    }

    #[Route('/new-csv', name: 'app_pregunta_new_csv', methods: ['GET'])]
    public function newCsv(
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository
    ): Response {
        // Optimizar consultas con ordenamiento
        $temas = $temaRepository->createQueryBuilder('t')
            ->andWhere('t.activo = :activo')
            ->andWhere('t.categoria = :categoria')
            ->setParameter('activo', true)
            ->setParameter('categoria', CategoriaOposicion::POLICIA)
            ->orderBy('t.nombre', 'ASC')
            ->getQuery()
            ->getResult();
        
        $leyes = $leyRepository->createQueryBuilder('l')
            ->orderBy('l.nombre', 'ASC')
            ->getQuery()
            ->getResult();

        return $this->render('pregunta/new_csv.html.twig', [
            'temas' => $temas,
            'leyes' => $leyes,
        ]);
    }

    #[Route('/pegar', name: 'app_pregunta_pegar', methods: ['GET'])]
    public function pegar(TemaRepository $temaRepository, Request $request): Response
    {
        return $this->renderPegar($temaRepository, $request, false);
    }

    #[Route('/pegar-examen-semanal', name: 'app_examen_semanal_pegar', methods: ['GET'])]
    public function pegarExamenSemanal(
        TemaRepository $temaRepository,
        GrupoRepository $grupoRepository,
        UserRepository $userRepository,
        Request $request
    ): Response {
        return $this->renderPegar($temaRepository, $request, true, $grupoRepository, $userRepository);
    }

    #[Route('/continuar-borrador-examen/{id}', name: 'app_pregunta_continuar_borrador_examen', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function continuarBorradorExamen(
        int $id,
        Request $request,
        ExamenSemanalRepository $examenSemanalRepository,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository,
        BloquePreguntasParser $parser,
        ExamenSemanalDesdePegado $examenSemanalDesdePegado,
        EntityManagerInterface $entityManager
    ): Response {
        $examen = $examenSemanalRepository->find($id);
        if (!$examen instanceof ExamenSemanal || !$examen->isBorrador()) {
            $this->addFlash('error', 'Ese borrador ya no está disponible.');

            return $this->redirectToRoute('app_examen_semanal_index');
        }

        $meta = $examen->getBorradorMeta() ?? [];
        if (($meta['tipo'] ?? '') === 'municipal') {
            return $this->redirectToRoute('app_pregunta_municipal_continuar_borrador_examen', ['id' => $id]);
        }

        $bloque = (string) $examen->getBloqueBorrador();
        $session = $request->getSession();
        $session->set('examen_semanal_pegar', $examenSemanalDesdePegado->datosDesdeExamen($examen));
        $session->set('examen_semanal_bloque', $bloque);
        $temaIds = is_array($meta['temaIds'] ?? null) ? $meta['temaIds'] : [];

        return $this->previsualizarPegado(
            $request,
            $this->filtrarPegado(
                $bloque,
                (string) ($meta['modo'] ?? 'unico'),
                (int) ($meta['temaId'] ?? 0),
                (int) ($meta['leyId'] ?? 0),
                array_map(static fn ($temaId): int => (int) $temaId, $temaIds),
                $temaRepository,
                $leyRepository,
                $articuloRepository,
                $parser,
                ExamenSemanalDesdePegado::CANTIDAD,
                $entityManager
            ),
            $bloque,
            (string) $examen->getDificultad()
        );
    }

    #[Route('/procesar-pegar', name: 'app_pregunta_procesar_pegar', methods: ['POST'])]
    public function procesarPegar(
        Request $request,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository,
        BloquePreguntasParser $parser,
        ExamenSemanalDesdePegado $examenSemanalDesdePegado,
        DificultadExamenService $dificultadExamenService,
        EntityManagerInterface $entityManager
    ): Response {
        $preparado = $this->prepararDestinoExamen($request, $examenSemanalDesdePegado, 'general');
        if ($preparado !== null) {
            return $preparado;
        }

        if ((string) $request->request->get('modo', 'unico') === 'aleatorio') {
            return $this->procesarPegarAleatorio($request, $temaRepository, $leyRepository, $articuloRepository, $parser, $dificultadExamenService, $entityManager);
        }

        $temaId = Consulta::entero($request->request, 'tema');
        $leyId = Consulta::entero($request->request, 'ley');
        $dificultad = (string) $request->request->get('dificultad', '');
        $bloque = (string) $request->request->get('bloque', '');

        if ($temaId <= 0 || $leyId <= 0 || !$dificultadExamenService->acepta($dificultad, true)) {
            $this->addFlash('error', 'Debes completar todos los campos: Tema, Ley y Dificultad.');

            return $this->redirectToRoute($this->rutaPegado($request));
        }

        $tema = $temaRepository->find($temaId);
        $ley = $leyRepository->find($leyId);
        $leyDelTema = $tema && $tema->getLeyes()->exists(static fn ($i, $leyTema) => $leyTema->getId() === $leyId);

        if (!$tema || !$tema->isActivo() || !$ley || !$leyDelTema) {
            $this->addFlash('error', 'El tema o la ley seleccionados no son válidos.');

            return $this->redirectToRoute($this->rutaPegado($request));
        }

        return $this->previsualizarPegado(
            $request,
            $this->filtrarPegado($bloque, 'unico', $temaId, $leyId, [], $temaRepository, $leyRepository, $articuloRepository, $parser, $this->maximoPegado(), $entityManager),
            $bloque,
            $dificultad
        );
    }

    #[Route('/descargar-csv-ejemplo', name: 'app_pregunta_descargar_csv_ejemplo', methods: ['GET'])]
    public function descargarCsvEjemplo(): Response
    {
        $contenido = "id,texto,opcion_a,opcion_b,opcion_c,opcion_d,respuesta_correcta,retroalimentacion,tema_id,ley_id,articulo_id,dificultad\n";
        $contenido .= ",\"¿Cuál es la capital de España?\",\"Madrid\",\"Barcelona\",\"Valencia\",\"Sevilla\",\"A\",\"Madrid es la capital de España desde 1561.\",1,1,1,\"facil\"\n";
        $contenido .= ",\"¿Cuántas comunidades autónomas tiene España?\",\"15\",\"17\",\"19\",\"21\",\"B\",\"España tiene 17 comunidades autónomas y 2 ciudades autónomas.\",1,1,1,\"moderada\"\n";

        $response = new Response($contenido);
        $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="ejemplo_preguntas.csv"');

        return $response;
    }

    #[Route('/procesar-csv', name: 'app_pregunta_procesar_csv', methods: ['POST'])]
    public function procesarCsv(
        Request $request,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository
    ): Response {
        $temaId = Consulta::entero($request->request, 'tema');
        $leyId = Consulta::entero($request->request, 'ley');
        $articuloId = Consulta::entero($request->request, 'articulo');
        $dificultad = $request->request->get('dificultad', '');

        // Validar campos requeridos
        if ($temaId <= 0 || $leyId <= 0 || $articuloId <= 0 || empty($dificultad)) {
            $this->addFlash('error', 'Debes completar todos los campos: Tema, Ley, Artículo y Dificultad.');
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        $tema = $temaRepository->find($temaId);
        $ley = $leyRepository->find($leyId);
        $articulo = $articuloRepository->find($articuloId);

        if (!$tema || !$ley || !$articulo) {
            $this->addFlash('error', 'Uno o más campos seleccionados no son válidos.');
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        /** @var UploadedFile|null $archivo */
        $archivo = $request->files->get('archivo_csv');

        if (!$archivo) {
            $this->addFlash('error', 'Debes seleccionar un archivo CSV.');
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        // Validar extensión
        $extension = strtolower($archivo->getClientOriginalExtension());
        if ($extension !== 'csv') {
            $this->addFlash('error', 'El archivo debe ser un CSV (extensión .csv).');
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        // Validar tamaño del archivo (máximo 5MB)
        $maxSize = 5 * 1024 * 1024; // 5MB
        if ($archivo->getSize() > $maxSize) {
            $this->addFlash('error', 'El archivo CSV no puede ser mayor a 5MB.');
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        // Leer y parsear CSV de forma eficiente
        $contenido = file_get_contents($archivo->getPathname());
        
        // Detectar encoding y convertir a UTF-8 si es necesario
        $encoding = mb_detect_encoding($contenido, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', $encoding);
        }
        
        $lineas = str_getcsv($contenido, "\n");
        
        // Filtrar líneas vacías
        $lineas = array_filter($lineas, function($linea) {
            return trim($linea) !== '';
        });
        $lineas = array_values($lineas); // Reindexar
        
        if (count($lineas) < 2) {
            $this->addFlash('error', 'El archivo CSV debe tener al menos una fila de datos (además del encabezado).');
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        // Limitar número máximo de preguntas (1000 por seguridad)
        $maxPreguntas = 1000;
        if (count($lineas) > $maxPreguntas + 1) {
            $this->addFlash('error', "El archivo CSV no puede tener más de {$maxPreguntas} preguntas. Por favor, divide el archivo en partes más pequeñas.");
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        // Procesar encabezado
        $encabezado = str_getcsv(array_shift($lineas));
        $encabezado = array_map('trim', $encabezado);
        $encabezado = array_map('strtolower', $encabezado);

        $camposRequeridos = ['texto', 'opcion_a', 'opcion_b', 'opcion_c', 'opcion_d', 'respuesta_correcta'];
        $camposOpcionales = ['id', 'retroalimentacion'];

        // Validar encabezado
        foreach ($camposRequeridos as $campo) {
            if (!in_array($campo, $encabezado)) {
                $this->addFlash('error', "El archivo CSV debe contener la columna: {$campo}");
                return $this->redirectToRoute('app_pregunta_new_csv');
            }
        }

        // Crear mapeo de índices
        $indices = [];
        foreach ($encabezado as $idx => $col) {
            $indices[$col] = $idx;
        }

        // Procesar preguntas
        $preguntas = [];
        $errores = [];

        foreach ($lineas as $numLinea => $linea) {
            $numLinea = $numLinea + 2; // +2 porque empezamos desde la línea 2 (después del encabezado)
            
            // Saltar líneas vacías
            if (trim($linea) === '') {
                continue;
            }
            
            $datos = str_getcsv($linea);

            if (count($datos) < count($camposRequeridos)) {
                $errores[] = "Línea {$numLinea}: No tiene suficientes columnas (esperadas: " . count($camposRequeridos) . ", encontradas: " . count($datos) . ").";
                continue;
            }

            // ID es opcional - si está vacío o no existe, será null
            $idPregunta = null;
            if (isset($indices['id'])) {
                $idValue = trim($datos[$indices['id']] ?? '');
                if (!empty($idValue) && is_numeric($idValue)) {
                    $idPregunta = (int)$idValue;
                }
            }

            $texto = trim($datos[$indices['texto']] ?? '');
            $opcionA = trim($datos[$indices['opcion_a']] ?? '');
            $opcionB = trim($datos[$indices['opcion_b']] ?? '');
            $opcionC = trim($datos[$indices['opcion_c']] ?? '');
            $opcionD = trim($datos[$indices['opcion_d']] ?? '');
            $respuestaCorrecta = strtoupper(trim($datos[$indices['respuesta_correcta']] ?? ''));
            $retroalimentacion = trim($datos[$indices['retroalimentacion']] ?? '');

            // Validar campos requeridos
            if (empty($texto)) {
                $errores[] = "Línea {$numLinea}: El texto de la pregunta es requerido.";
                continue;
            }

            if (empty($opcionA) || empty($opcionB) || empty($opcionC) || empty($opcionD)) {
                $errores[] = "Línea {$numLinea}: Todas las opciones (A, B, C, D) son requeridas.";
                continue;
            }

            if (!in_array($respuestaCorrecta, ['A', 'B', 'C', 'D'])) {
                $errores[] = "Línea {$numLinea}: La respuesta correcta debe ser A, B, C o D.";
                continue;
            }

            $preguntas[] = [
                'id' => $idPregunta,
                'texto' => $texto,
                'opcionA' => $opcionA,
                'opcionB' => $opcionB,
                'opcionC' => $opcionC,
                'opcionD' => $opcionD,
                'respuestaCorrecta' => $respuestaCorrecta,
                'retroalimentacion' => $retroalimentacion,
                'linea' => $numLinea,
            ];
        }

        if (!empty($errores)) {
            $mensajeErrores = implode("\n", array_slice($errores, 0, 10));
            if (count($errores) > 10) {
                $mensajeErrores .= "\n... y " . (count($errores) - 10) . " errores más.";
            }
            $this->addFlash('error', "Errores encontrados en el CSV:\n" . $mensajeErrores);
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        if (empty($preguntas)) {
            $this->addFlash('error', 'No se encontraron preguntas válidas en el archivo CSV.');
            return $this->redirectToRoute('app_pregunta_new_csv');
        }

        // Guardar datos en sesión para la confirmación
        $request->getSession()->set('preguntas_csv', $preguntas);
        $request->getSession()->set('preguntas_csv_tema', $temaId);
        $request->getSession()->set('preguntas_csv_ley', $leyId);
        $request->getSession()->set('preguntas_csv_articulo', $articuloId);
        $request->getSession()->set('preguntas_csv_dificultad', $dificultad);
        $request->getSession()->set('preguntas_csv_origen', 'csv');

        return $this->render('pregunta/preview_csv.html.twig', [
            'preguntas' => $preguntas,
            'tema' => $tema,
            'ley' => $ley,
            'articulo' => $articulo,
            'dificultad' => $dificultad,
            'total' => count($preguntas),
        ]);
    }

    #[Route('/confirmar-crear-csv', name: 'app_pregunta_confirmar_crear_csv', methods: ['POST'])]
    public function confirmarCrearCsv(
        Request $request,
        EntityManagerInterface $entityManager,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository,
        BloquePreguntasParser $parser,
        ExamenSemanalDesdePegado $examenSemanalDesdePegado,
        PreguntasImpresion $impresion,
        ExamenSemanalPdf $pdf
    ): Response {
        // Validar token CSRF
        if (!$this->isCsrfTokenValid('confirmar_csv', $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido. Por favor, intenta de nuevo.');
            return $this->redirectToRoute($this->rutaOrigenPreguntas($request));
        }

        $session = $request->getSession();
        $omitidasAlGuardar = [];

        $origenPegado = $session->get('preguntas_csv_origen');
        $esPegado = $origenPegado === 'pegar' || $origenPegado === 'pegar_examen';

        if ($esPegado && $request->request->has('bloque')) {
            $temaIds = $session->get('preguntas_csv_temas', []);
            if (!is_array($temaIds)) {
                $temaIds = [];
            }
            $filtrado = $this->filtrarPegado(
                (string) $request->request->get('bloque', ''),
                (string) $session->get('preguntas_csv_modo', 'unico'),
                (int) $session->get('preguntas_csv_tema', 0),
                (int) $session->get('preguntas_csv_ley', 0),
                array_map(static fn ($id): int => (int) $id, $temaIds),
                $temaRepository,
                $leyRepository,
                $articuloRepository,
                $parser,
                $this->maximoPegado(),
                $entityManager
            );
            if ($filtrado['fatal'] !== null) {
                $this->addFlash('error', $filtrado['fatal']);

                return $this->redirectToRoute($this->rutaPegado($request));
            }

            $accion = (string) $request->request->get('accion', '');
            $bloqueEditado = (string) $request->request->get('bloque', '');
            if ($accion === 'borrador' && $origenPegado === 'pegar_examen') {
                $session->set('preguntas_csv_modo', $filtrado['temasAleatorios'] ? 'aleatorio' : 'unico');
                $session->set('preguntas_csv_temas', $filtrado['temaIds']);
                $primeraBorrador = $filtrado['preguntas'][0] ?? null;
                if (is_array($primeraBorrador)) {
                    $session->set('preguntas_csv_tema', (int) ($primeraBorrador['temaId'] ?? $filtrado['tema']?->getId() ?? $session->get('preguntas_csv_tema', 0)));
                    $session->set('preguntas_csv_ley', (int) ($primeraBorrador['leyId'] ?? $filtrado['ley']?->getId() ?? $session->get('preguntas_csv_ley', 0)));
                }
                $temasBorrador = $session->get('preguntas_csv_temas', []);

                return $this->guardarBorradorPegado(
                    $request,
                    $examenSemanalDesdePegado,
                    'general',
                    $bloqueEditado,
                    count($filtrado['preguntas']),
                    $filtrado['omitidas'],
                    [
                        'tipo' => 'general',
                        'modo' => (string) $session->get('preguntas_csv_modo', 'unico'),
                        'temaId' => (int) $session->get('preguntas_csv_tema', 0),
                        'leyId' => (int) $session->get('preguntas_csv_ley', 0),
                        'temaIds' => array_values(array_map(static fn ($temaId): int => (int) $temaId, is_array($temasBorrador) ? $temasBorrador : [])),
                    ]
                );
            }

            if ($accion === 'pdf' && $filtrado['preguntas'] !== []) {
                return $this->descargarPdfPegado($impresion, $pdf, $filtrado, $request);
            }

            if ($filtrado['preguntas'] === [] || $accion !== 'guardar') {
                return $this->previsualizarPegado(
                    $request,
                    $filtrado,
                    $bloqueEditado,
                    (string) $session->get('preguntas_csv_dificultad', '')
                );
            }

            $primera = $filtrado['preguntas'][0];
            $session->set('preguntas_csv', $filtrado['preguntas']);
            $session->set('preguntas_csv_tema', (int) ($primera['temaId'] ?? $filtrado['tema']?->getId() ?? 0));
            $session->set('preguntas_csv_ley', (int) ($primera['leyId'] ?? $filtrado['ley']?->getId() ?? 0));
            $session->set('preguntas_csv_articulo', (int) $primera['articuloId']);
            $omitidasAlGuardar = $filtrado['omitidas'];
        }

        $preguntas = $session->get('preguntas_csv', []);
        $temaId = $session->get('preguntas_csv_tema', 0);
        $leyId = $session->get('preguntas_csv_ley', 0);
        $articuloId = $session->get('preguntas_csv_articulo', 0);
        $dificultad = $session->get('preguntas_csv_dificultad', '');

        if (empty($preguntas) || $temaId <= 0 || $leyId <= 0 || $articuloId <= 0 || empty($dificultad)) {
            $this->addFlash('error', $esPegado
                ? 'Sesión expirada. Por favor, vuelve a pegar el bloque.'
                : 'Sesión expirada. Por favor, vuelve a cargar el CSV.');
            return $this->redirectToRoute($this->rutaOrigenPreguntas($request));
        }

        $tema = $temaRepository->find($temaId);
        $ley = $leyRepository->find($leyId);
        $articulo = $articuloRepository->find($articuloId);

        if (!$tema || !$ley || !$articulo) {
            $this->addFlash('error', 'Uno o más campos seleccionados no son válidos.');
            return $this->redirectToRoute($this->rutaOrigenPreguntas($request));
        }

        $creadas = 0;
        $actualizadas = 0;
        $errores = [];
        $guardadas = [];
        $examenCreado = null;
        $batchSize = 100; // Procesar en lotes de 100 para mejor performance

        if ($origenPegado === 'pegar_examen') {
            $idsExistentes = [];
            foreach ($preguntas as $preguntaData) {
                if (!empty($preguntaData['id'])) {
                    $idsExistentes[] = (int) $preguntaData['id'];
                }
            }
            $yaRespondidas = $entityManager->getRepository(\App\Entity\Examen::class)->idsConRespuesta($idsExistentes);
            if ($yaRespondidas !== []) {
                $this->addFlash('error', 'No se publica: hay preguntas que algún alumno ya ha respondido. Guárdalo como borrador o genera preguntas nuevas.');

                return $this->redirectToRoute($this->rutaOrigenPreguntas($request));
            }
        }

        // Usar transacción para asegurar atomicidad
        $connection = $entityManager->getConnection();
        $connection->beginTransaction();
        
        // Obtener repositorio de preguntas
        $preguntaRepository = $entityManager->getRepository(Pregunta::class);
        
        try {
            foreach ($preguntas as $index => $preguntaData) {
                try {
                    $pregunta = null;
                    $esActualizacion = false;

                    // Si hay ID, intentar buscar la pregunta existente
                    if (!empty($preguntaData['id'])) {
                        $pregunta = $preguntaRepository->find($preguntaData['id']);
                        if ($pregunta) {
                            $esActualizacion = true;
                        }
                    }

                    // Si no existe, crear nueva
                    if (!$pregunta) {
                        $pregunta = new Pregunta();
                    }

                    // Actualizar o establecer valores
                    $pregunta->setTexto($preguntaData['texto']);
                    $pregunta->setOpcionA($preguntaData['opcionA']);
                    $pregunta->setOpcionB($preguntaData['opcionB']);
                    $pregunta->setOpcionC($preguntaData['opcionC']);
                    $pregunta->setOpcionD($preguntaData['opcionD']);
                    $pregunta->setRespuestaCorrecta($preguntaData['respuestaCorrecta']);
                    $pregunta->setRetroalimentacion($preguntaData['retroalimentacion'] ?: null);
                    $temaPregunta = $tema;
                    $leyPregunta = $ley;
                    if (!empty($preguntaData['temaId']) || !empty($preguntaData['leyId'])) {
                        $temaAsignado = $temaRepository->find((int) ($preguntaData['temaId'] ?? 0));
                        $leyAsignada = $leyRepository->find((int) ($preguntaData['leyId'] ?? 0));
                        $leyDelTema = $temaAsignado && $leyAsignada && $temaAsignado->getLeyes()->exists(
                            static fn ($i, $leyTema) => $leyTema->getId() === $leyAsignada->getId()
                        );
                        if (!$temaAsignado || !$leyAsignada || !$leyDelTema) {
                            $errores[] = 'Línea ' . ($preguntaData['linea'] ?? '?') . ': el tema o la ley de la pregunta no son válidos.';
                            continue;
                        }
                        $temaPregunta = $temaAsignado;
                        $leyPregunta = $leyAsignada;
                    }

                    $pregunta->setDificultad($dificultad);
                    $pregunta->setTema($temaPregunta);
                    $pregunta->setLey($leyPregunta);
                    $articuloPregunta = $articulo->getLey()?->getId() === $leyPregunta->getId() ? $articulo : null;
                    if (!empty($preguntaData['articuloId'])) {
                        $articuloAsignado = $articuloRepository->find((int) $preguntaData['articuloId']);
                        if ($articuloAsignado && $articuloAsignado->getLey()?->getId() === $leyPregunta->getId()) {
                            $articuloPregunta = $articuloAsignado;
                        }
                    }
                    if (!$articuloPregunta) {
                        $errores[] = 'Línea ' . ($preguntaData['linea'] ?? '?') . ': no se pudo asignar el artículo.';
                        continue;
                    }
                    $pregunta->setArticulo($articuloPregunta);

                    if (!$esActualizacion) {
                        $pregunta->setActivo(true);
                    }
                    if ($origenPegado === 'pegar_examen') {
                        $pregunta->setReservadaExamen(true);
                        $pregunta->setActivo(true);
                    }

                    $entityManager->persist($pregunta);
                    $guardadas[] = $pregunta;
                    
                    if ($esActualizacion) {
                        $actualizadas++;
                    } else {
                        $creadas++;
                    }

                    // Flush en lotes para mejor performance
                    if (($index + 1) % $batchSize === 0) {
                        $entityManager->flush();
                    }
                } catch (\Exception $e) {
                    $errores[] = "Línea {$preguntaData['linea']}: " . $e->getMessage();
                }
            }

            // Flush final para las preguntas restantes
            $entityManager->flush();
            if ($origenPegado === 'pegar_examen') {
                $datosExamen = $session->get('examen_semanal_pegar');
                $usuario = $this->getUser();
                if (!is_array($datosExamen) || ($datosExamen['tipo'] ?? '') !== 'general' || !$usuario instanceof User) {
                    throw new \RuntimeException('Faltan los datos del examen semanal. Vuelve a empezar.');
                }
                if ($guardadas === []) {
                    throw new \RuntimeException('No hay preguntas válidas para crear el examen.');
                }
                $datosExamen['dificultad'] = $dificultad;
                $examenCreado = $examenSemanalDesdePegado->crear($usuario, $datosExamen, $guardadas, []);
            }
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $this->addFlash('error', 'Error al guardar las preguntas: ' . $e->getMessage());
            return $this->redirectToRoute($this->rutaOrigenPreguntas($request));
        }

        // Limpiar sesión
        $session->remove('preguntas_csv');
        $session->remove('preguntas_csv_tema');
        $session->remove('preguntas_csv_ley');
        $session->remove('preguntas_csv_articulo');
        $session->remove('preguntas_csv_dificultad');
        $session->remove('preguntas_csv_origen');
        $session->remove('preguntas_csv_modo');
        $session->remove('preguntas_csv_temas');
        if ($examenCreado !== null) {
            $session->remove('examen_semanal_pegar');
            $session->remove('examen_semanal_bloque');
        }

        if ($omitidasAlGuardar !== []) {
            $this->addFlash('warning', $this->textoOmitidas($omitidasAlGuardar));
        }

        if (!empty($errores)) {
            $mensajeErrores = implode("\n", array_slice($errores, 0, 5));
            $mensaje = "Se procesaron {$creadas} preguntas nuevas";
            if ($actualizadas > 0) {
                $mensaje .= " y se actualizaron {$actualizadas} preguntas existentes";
            }
            $mensaje .= ", pero hubo algunos errores:\n" . $mensajeErrores;
            $this->addFlash('warning', $mensaje);
        } elseif ($examenCreado === null) {
            $mensaje = "Se crearon correctamente {$creadas} preguntas nuevas";
            if ($actualizadas > 0) {
                $mensaje .= " y se actualizaron {$actualizadas} preguntas existentes";
            }
            $mensaje .= ".";
            $this->addFlash('success', $mensaje);
        }

        if ($examenCreado !== null) {
            try {
                $examenSemanalDesdePegado->notificar($examenCreado);
                $examenSemanalDesdePegado->invalidarCache();
            } catch (\Exception $e) {
                error_log('Error al crear notificaciones de examen semanal: ' . $e->getMessage());
            }
            $this->addFlash('success', sprintf(
                'Examen semanal «%s» creado con %d preguntas.',
                $examenCreado->getNombre(),
                $examenCreado->getNumeroPreguntas()
            ));

            return $this->redirectToRoute('app_examen_semanal_index');
        }

        return $this->redirectToRoute('app_pregunta_index');
    }

    #[Route('/descargar-por-tema', name: 'app_pregunta_descargar_por_tema', methods: ['GET'])]
    public function descargarPorTema(
        PreguntaRepository $preguntaRepository,
        TemaRepository $temaRepository,
        Request $request
    ): Response {
        $temaId = Consulta::entero($request->query, 'tema');
        
        if ($temaId <= 0) {
            $this->addFlash('error', 'Debes seleccionar un tema para descargar las preguntas.');
            return $this->redirectToRoute('app_pregunta_index');
        }

        $tema = $temaRepository->find($temaId);
        if (!$tema) {
            $this->addFlash('error', 'Tema no encontrado.');
            return $this->redirectToRoute('app_pregunta_index');
        }

        // Obtener todas las preguntas del tema (sin paginación)
        $preguntas = $preguntaRepository->findBy(
            ['tema' => $tema],
            ['id' => 'ASC']
        );

        // Función auxiliar para escapar valores CSV
        $escapeCsv = function($value) {
            if ($value === null || $value === '') {
                return '';
            }
            // Convertir a string por si acaso
            $value = (string)$value;
            // Verificar si necesita ser envuelto en comillas (contiene comas, saltos de línea o comillas)
            $needsQuotes = strpos($value, ',') !== false || strpos($value, "\n") !== false || strpos($value, "\r") !== false || strpos($value, '"') !== false;
            if ($needsQuotes) {
                // Escapar comillas dobles y envolver en comillas
                $value = str_replace('"', '""', $value);
                return '"' . $value . '"';
            }
            return $value;
        };

        // Generar CSV con todas las columnas necesarias para actualización
        $contenido = "id,texto,opcion_a,opcion_b,opcion_c,opcion_d,respuesta_correcta,retroalimentacion,tema_id,ley_id,articulo_id,dificultad\n";

        foreach ($preguntas as $pregunta) {
            $id = $pregunta->getId();
            $texto = strip_tags($pregunta->getTexto());
            $opcionA = strip_tags($pregunta->getOpcionA());
            $opcionB = strip_tags($pregunta->getOpcionB());
            $opcionC = strip_tags($pregunta->getOpcionC());
            $opcionD = strip_tags($pregunta->getOpcionD());
            $respuestaCorrecta = strtoupper($pregunta->getRespuestaCorrecta());
            $retroalimentacion = $pregunta->getRetroalimentacion() ? strip_tags($pregunta->getRetroalimentacion()) : '';
            $temaId = $pregunta->getTema() ? $pregunta->getTema()->getId() : '';
            $leyId = $pregunta->getLey() ? $pregunta->getLey()->getId() : '';
            $articuloId = $pregunta->getArticulo() ? $pregunta->getArticulo()->getId() : '';
            $dificultad = $pregunta->getDificultad();

            $contenido .= $id . ',';
            $contenido .= $escapeCsv($texto) . ',';
            $contenido .= $escapeCsv($opcionA) . ',';
            $contenido .= $escapeCsv($opcionB) . ',';
            $contenido .= $escapeCsv($opcionC) . ',';
            $contenido .= $escapeCsv($opcionD) . ',';
            $contenido .= $escapeCsv($respuestaCorrecta) . ',';
            $contenido .= $escapeCsv($retroalimentacion) . ',';
            $contenido .= $temaId . ',';
            $contenido .= $leyId . ',';
            $contenido .= $articuloId . ',';
            $contenido .= $escapeCsv($dificultad) . "\n";
        }

        // Crear respuesta con el archivo CSV
        $nombreArchivo = 'preguntas_tema_' . $tema->getId() . '_' . date('Y-m-d') . '.csv';
        $nombreArchivo = preg_replace('/[^a-zA-Z0-9._-]/', '_', $nombreArchivo);

        $response = new Response($contenido);
        $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $nombreArchivo . '"');

        return $response;
    }

    #[Route('/actualizar-csv', name: 'app_pregunta_actualizar_csv', methods: ['GET'])]
    public function actualizarCsv(): Response
    {
        return $this->render('pregunta/actualizar_csv.html.twig');
    }

    #[Route('/procesar-actualizar-csv', name: 'app_pregunta_procesar_actualizar_csv', methods: ['POST'])]
    public function procesarActualizarCsv(
        Request $request,
        PreguntaRepository $preguntaRepository,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository
    ): Response {
        /** @var UploadedFile|null $archivo */
        $archivo = $request->files->get('archivo_csv');

        if (!$archivo) {
            $this->addFlash('error', 'Debes seleccionar un archivo CSV.');
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Validar extensión
        $extension = strtolower($archivo->getClientOriginalExtension());
        if ($extension !== 'csv') {
            $this->addFlash('error', 'El archivo debe ser un CSV (extensión .csv).');
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Validar tamaño del archivo (máximo 5MB)
        $maxSize = 5 * 1024 * 1024; // 5MB
        if ($archivo->getSize() > $maxSize) {
            $this->addFlash('error', 'El archivo CSV no puede ser mayor a 5MB.');
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Leer y parsear CSV de forma eficiente
        $contenido = file_get_contents($archivo->getPathname());
        
        // Detectar encoding y convertir a UTF-8 si es necesario
        $encoding = mb_detect_encoding($contenido, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', $encoding);
        }
        
        $lineas = str_getcsv($contenido, "\n");
        
        // Filtrar líneas vacías
        $lineas = array_filter($lineas, function($linea) {
            return trim($linea) !== '';
        });
        $lineas = array_values($lineas); // Reindexar
        
        if (count($lineas) < 2) {
            $this->addFlash('error', 'El archivo CSV debe tener al menos una fila de datos (además del encabezado).');
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Limitar número máximo de preguntas (1000 por seguridad)
        $maxPreguntas = 1000;
        if (count($lineas) > $maxPreguntas + 1) {
            $this->addFlash('error', "El archivo CSV no puede tener más de {$maxPreguntas} preguntas. Por favor, divide el archivo en partes más pequeñas.");
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Procesar encabezado
        $encabezado = str_getcsv(array_shift($lineas));
        $encabezado = array_map('trim', $encabezado);
        $encabezado = array_map('strtolower', $encabezado);

        $camposRequeridos = ['id', 'texto', 'opcion_a', 'opcion_b', 'opcion_c', 'opcion_d', 'respuesta_correcta', 'tema_id', 'ley_id', 'articulo_id', 'dificultad'];
        $camposOpcionales = ['retroalimentacion'];

        // Validar encabezado
        foreach ($camposRequeridos as $campo) {
            if (!in_array($campo, $encabezado)) {
                $this->addFlash('error', "El archivo CSV debe contener la columna: {$campo}");
                return $this->redirectToRoute('app_pregunta_actualizar_csv');
            }
        }

        // Crear mapeo de índices
        $indices = [];
        foreach ($encabezado as $idx => $col) {
            $indices[$col] = $idx;
        }

        // Procesar preguntas
        $preguntas = [];
        $errores = [];

        foreach ($lineas as $numLinea => $linea) {
            $numLinea = $numLinea + 2; // +2 porque empezamos desde la línea 2 (después del encabezado)
            
            // Saltar líneas vacías
            if (trim($linea) === '') {
                continue;
            }
            
            $datos = str_getcsv($linea);

            if (count($datos) < count($camposRequeridos)) {
                $errores[] = "Línea {$numLinea}: No tiene suficientes columnas (esperadas: " . count($camposRequeridos) . ", encontradas: " . count($datos) . ").";
                continue;
            }

            // ID es requerido para actualización
            $idValue = trim($datos[$indices['id']] ?? '');
            if (empty($idValue) || !is_numeric($idValue)) {
                $errores[] = "Línea {$numLinea}: El ID es requerido y debe ser numérico.";
                continue;
            }
            $idPregunta = (int)$idValue;

            $texto = trim($datos[$indices['texto']] ?? '');
            $opcionA = trim($datos[$indices['opcion_a']] ?? '');
            $opcionB = trim($datos[$indices['opcion_b']] ?? '');
            $opcionC = trim($datos[$indices['opcion_c']] ?? '');
            $opcionD = trim($datos[$indices['opcion_d']] ?? '');
            $respuestaCorrecta = strtoupper(trim($datos[$indices['respuesta_correcta']] ?? ''));
            $retroalimentacion = trim($datos[$indices['retroalimentacion']] ?? '');
            $temaId = trim($datos[$indices['tema_id']] ?? '');
            $leyId = trim($datos[$indices['ley_id']] ?? '');
            $articuloId = trim($datos[$indices['articulo_id']] ?? '');
            $dificultad = trim($datos[$indices['dificultad']] ?? '');

            // Validar campos requeridos
            if (empty($texto)) {
                $errores[] = "Línea {$numLinea}: El texto de la pregunta es requerido.";
                continue;
            }

            if (empty($opcionA) || empty($opcionB) || empty($opcionC) || empty($opcionD)) {
                $errores[] = "Línea {$numLinea}: Todas las opciones (A, B, C, D) son requeridas.";
                continue;
            }

            if (!in_array($respuestaCorrecta, ['A', 'B', 'C', 'D'])) {
                $errores[] = "Línea {$numLinea}: La respuesta correcta debe ser A, B, C o D.";
                continue;
            }

            if (empty($temaId) || !is_numeric($temaId)) {
                $errores[] = "Línea {$numLinea}: El tema_id es requerido y debe ser numérico.";
                continue;
            }

            if (empty($leyId) || !is_numeric($leyId)) {
                $errores[] = "Línea {$numLinea}: El ley_id es requerido y debe ser numérico.";
                continue;
            }

            if (empty($articuloId) || !is_numeric($articuloId)) {
                $errores[] = "Línea {$numLinea}: El articulo_id es requerido y debe ser numérico.";
                continue;
            }

            if (empty($dificultad)) {
                $errores[] = "Línea {$numLinea}: La dificultad es requerida.";
                continue;
            }

            $preguntas[] = [
                'id' => $idPregunta,
                'texto' => $texto,
                'opcionA' => $opcionA,
                'opcionB' => $opcionB,
                'opcionC' => $opcionC,
                'opcionD' => $opcionD,
                'respuestaCorrecta' => $respuestaCorrecta,
                'retroalimentacion' => $retroalimentacion,
                'temaId' => (int)$temaId,
                'leyId' => (int)$leyId,
                'articuloId' => (int)$articuloId,
                'dificultad' => $dificultad,
                'linea' => $numLinea,
            ];
        }

        if (!empty($errores)) {
            $mensajeErrores = implode("\n", array_slice($errores, 0, 10));
            if (count($errores) > 10) {
                $mensajeErrores .= "\n... y " . (count($errores) - 10) . " errores más.";
            }
            $this->addFlash('error', "Errores encontrados en el CSV:\n" . $mensajeErrores);
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        if (empty($preguntas)) {
            $this->addFlash('error', 'No se encontraron preguntas válidas en el archivo CSV.');
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Validar que las preguntas existan (guardar solo IDs para evitar problemas de serialización)
        $preguntasValidadas = [];
        foreach ($preguntas as $preguntaData) {
            $pregunta = $preguntaRepository->find($preguntaData['id']);
            if (!$pregunta) {
                $errores[] = "Línea {$preguntaData['linea']}: La pregunta con ID {$preguntaData['id']} no existe.";
                continue;
            }

            $tema = $temaRepository->find($preguntaData['temaId']);
            $ley = $leyRepository->find($preguntaData['leyId']);
            $articulo = $articuloRepository->find($preguntaData['articuloId']);

            if (!$tema || !$ley || !$articulo) {
                $errores[] = "Línea {$preguntaData['linea']}: Uno o más IDs (tema, ley, artículo) no son válidos.";
                continue;
            }

            // Guardar solo los datos y IDs, no las entidades (para evitar problemas de serialización)
            $preguntasValidadas[] = [
                'preguntaId' => $preguntaData['id'],
                'data' => $preguntaData,
                'temaId' => $preguntaData['temaId'],
                'leyId' => $preguntaData['leyId'],
                'articuloId' => $preguntaData['articuloId'],
            ];
        }

        if (!empty($errores)) {
            $mensajeErrores = implode("\n", array_slice($errores, 0, 10));
            if (count($errores) > 10) {
                $mensajeErrores .= "\n... y " . (count($errores) - 10) . " errores más.";
            }
            $this->addFlash('error', "Errores encontrados:\n" . $mensajeErrores);
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Guardar datos en sesión para la confirmación (solo IDs y datos, no entidades)
        $request->getSession()->set('preguntas_actualizar_csv', $preguntasValidadas);

        // Cargar entidades completas solo para la previsualización
        $preguntasParaPreview = [];
        foreach ($preguntasValidadas as $item) {
            $pregunta = $preguntaRepository->find($item['preguntaId']);
            $tema = $temaRepository->find($item['temaId']);
            $ley = $leyRepository->find($item['leyId']);
            $articulo = $articuloRepository->find($item['articuloId']);

            $preguntasParaPreview[] = [
                'pregunta' => $pregunta,
                'data' => $item['data'],
                'tema' => $tema,
                'ley' => $ley,
                'articulo' => $articulo,
            ];
        }

        return $this->render('pregunta/preview_actualizar_csv.html.twig', [
            'preguntas' => $preguntasParaPreview,
            'total' => count($preguntasParaPreview),
        ]);
    }

    #[Route('/confirmar-actualizar-csv', name: 'app_pregunta_confirmar_actualizar_csv', methods: ['POST'])]
    public function confirmarActualizarCsv(
        Request $request,
        EntityManagerInterface $entityManager,
        PreguntaRepository $preguntaRepository,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository
    ): Response {
        // Validar token CSRF
        if (!$this->isCsrfTokenValid('actualizar_csv', $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido. Por favor, intenta de nuevo.');
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        $session = $request->getSession();
        $preguntasValidadas = $session->get('preguntas_actualizar_csv', []);

        if (empty($preguntasValidadas)) {
            $this->addFlash('error', 'Sesión expirada. Por favor, vuelve a cargar el CSV.');
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        $actualizadas = 0;
        $errores = [];
        $batchSize = 100;

        // Usar transacción para asegurar atomicidad
        $connection = $entityManager->getConnection();
        $connection->beginTransaction();
        
        try {
            foreach ($preguntasValidadas as $index => $item) {
                try {
                    // Re-cargar entidades desde la base de datos para evitar problemas de serialización
                    $pregunta = $preguntaRepository->find($item['preguntaId']);
                    if (!$pregunta) {
                        $errores[] = "Línea {$item['data']['linea']}: La pregunta con ID {$item['preguntaId']} no existe.";
                        continue;
                    }

                    $tema = $temaRepository->find($item['temaId']);
                    $ley = $leyRepository->find($item['leyId']);
                    $articulo = $articuloRepository->find($item['articuloId']);

                    if (!$tema || !$ley || !$articulo) {
                        $errores[] = "Línea {$item['data']['linea']}: Uno o más IDs (tema, ley, artículo) no son válidos.";
                        continue;
                    }

                    $data = $item['data'];

                    // Actualizar valores
                    $pregunta->setTexto($data['texto']);
                    $pregunta->setOpcionA($data['opcionA']);
                    $pregunta->setOpcionB($data['opcionB']);
                    $pregunta->setOpcionC($data['opcionC']);
                    $pregunta->setOpcionD($data['opcionD']);
                    $pregunta->setRespuestaCorrecta($data['respuestaCorrecta']);
                    $pregunta->setRetroalimentacion($data['retroalimentacion'] ?: null);
                    $pregunta->setDificultad($data['dificultad']);
                    $pregunta->setTema($tema);
                    $pregunta->setLey($ley);
                    $pregunta->setArticulo($articulo);

                    $entityManager->persist($pregunta);
                    $actualizadas++;

                    // Flush en lotes
                    if (($index + 1) % $batchSize === 0) {
                        $entityManager->flush();
                    }
                } catch (\Exception $e) {
                    $errores[] = "Línea {$item['data']['linea']}: " . $e->getMessage();
                }
            }

            // Flush final
            $entityManager->flush();
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            $this->addFlash('error', 'Error al actualizar las preguntas: ' . $e->getMessage());
            return $this->redirectToRoute('app_pregunta_actualizar_csv');
        }

        // Limpiar sesión
        $session->remove('preguntas_actualizar_csv');

        if (!empty($errores)) {
            $mensajeErrores = implode("\n", array_slice($errores, 0, 5));
            $this->addFlash('warning', "Se actualizaron {$actualizadas} preguntas, pero hubo algunos errores:\n" . $mensajeErrores);
        } else {
            $this->addFlash('success', "Se actualizaron correctamente {$actualizadas} preguntas.");
        }

        return $this->redirectToRoute('app_pregunta_index');
    }

    private const EXAMEN_PDF_NUM_PREGUNTAS = 50;

    #[Route('/examen-pdf', name: 'app_pregunta_examen_pdf', methods: ['POST'])]
    public function generarExamenPdf(
        Request $request,
        PreguntaRepository $preguntaRepository,
        TemaRepository $temaRepository,
        DificultadExamenService $dificultadExamenService
    ): Response {
        if (!$this->isCsrfTokenValid('examen_pdf', $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de seguridad inválido. Inténtalo de nuevo.');
            return $this->redirectToRoute('app_pregunta_index');
        }

        $temaIds = array_values(array_unique(array_filter(
            array_map('intval', (array) $request->request->all('temas')),
            static fn (int $id): bool => $id > 0
        )));

        if ($temaIds === []) {
            $this->addFlash('error', 'Debes seleccionar al menos un tema para generar el examen.');
            return $this->redirectToRoute('app_pregunta_index');
        }

        $dificultad = trim((string) $request->request->get('dificultad', ''));
        if (!$dificultadExamenService->acepta($dificultad)) {
            $this->addFlash('error', 'Esa dificultad no está disponible.');
            return $this->redirectToRoute('app_pregunta_index');
        }

        $temas = $temaRepository->findBy(['id' => $temaIds, 'activo' => true], ['nombre' => 'ASC']);
        if (count($temas) !== count($temaIds)) {
            $this->addFlash('error', 'Uno o más temas seleccionados no existen o no están activos.');
            return $this->redirectToRoute('app_pregunta_index');
        }

        $preguntasDisponibles = $preguntaRepository->findActivasByTemaIds($temaIds, $dificultad);
        if (count($preguntasDisponibles) < self::EXAMEN_PDF_NUM_PREGUNTAS) {
            $dificultadLabel = match ($dificultad) {
                'facil' => 'fácil',
                'moderada' => 'moderada',
                'dificil' => 'difícil',
                default => $dificultad,
            };
            $this->addFlash(
                'error',
                sprintf(
                    'No hay suficientes preguntas activas de dificultad %s en los temas seleccionados (%d disponibles; se necesitan %d).',
                    $dificultadLabel,
                    count($preguntasDisponibles),
                    self::EXAMEN_PDF_NUM_PREGUNTAS
                )
            );
            return $this->redirectToRoute('app_pregunta_index');
        }

        $preguntasSeleccionadas = $this->seleccionarPreguntasExamenPdf(
            $preguntasDisponibles,
            self::EXAMEN_PDF_NUM_PREGUNTAS
        );

        $preguntasParaPdf = [];
        foreach ($preguntasSeleccionadas as $pregunta) {
            $preguntasParaPdf[] = $this->mezclarOpcionesPreguntaParaPdf($pregunta);
        }

        $nombresTemas = array_map(static fn ($tema) => $tema->getNombre(), $temas);
        $dificultadLabel = match ($dificultad) {
            'facil' => 'Fácil',
            'moderada' => 'Moderada',
            'dificil' => 'Difícil',
            default => $dificultad,
        };

        $logoPath = $this->getParameter('kernel.project_dir') . '/public/images/logo-bispol.png';
        $logoSrc = null;
        if (is_readable($logoPath)) {
            $logoSrc = 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath));
        }

        $html = $this->renderView('pregunta/pdf_examen.html.twig', [
            'preguntas' => $preguntasParaPdf,
            'temasNombres' => $nombresTemas,
            'totalPreguntas' => self::EXAMEN_PDF_NUM_PREGUNTAS,
            'dificultadLabel' => $dificultadLabel,
            'logoSrc' => $logoSrc,
        ]);

        $options = new Options();
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);
        $options->set('defaultFont', 'DejaVu Sans');
        $options->setChroot($this->getParameter('kernel.project_dir') . '/public');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $nombreArchivo = sprintf(
            'examen_50_preguntas_%s_%s.pdf',
            $dificultad,
            date('Y-m-d_His')
        );

        return new Response(
            $dompdf->output(),
            Response::HTTP_OK,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $nombreArchivo . '"',
            ]
        );
    }

    /**
     * Selecciona N preguntas repartiendo de forma equitativa entre temas y mezclando el orden.
     *
     * @param Pregunta[] $preguntas
     * @return Pregunta[]
     */
    private function seleccionarPreguntasExamenPdf(array $preguntas, int $cantidad): array
    {
        $porTema = [];
        foreach ($preguntas as $pregunta) {
            $temaId = $pregunta->getTema()?->getId() ?? 0;
            $porTema[$temaId][] = $pregunta;
        }

        foreach ($porTema as &$lista) {
            shuffle($lista);
        }
        unset($lista);

        $temaIds = array_keys($porTema);
        $numTemas = count($temaIds);
        $base = intdiv($cantidad, $numTemas);
        $resto = $cantidad % $numTemas;

        $seleccionadas = [];
        $idsUsados = [];

        foreach ($temaIds as $i => $temaId) {
            $cuota = $base + ($i < $resto ? 1 : 0);
            $tomadas = 0;
            foreach ($porTema[$temaId] as $pregunta) {
                if ($tomadas >= $cuota) {
                    break;
                }
                $id = $pregunta->getId();
                if (isset($idsUsados[$id])) {
                    continue;
                }
                $seleccionadas[] = $pregunta;
                $idsUsados[$id] = true;
                ++$tomadas;
            }
        }

        if (count($seleccionadas) < $cantidad) {
            $restantes = [];
            foreach ($preguntas as $pregunta) {
                if (!isset($idsUsados[$pregunta->getId()])) {
                    $restantes[] = $pregunta;
                }
            }
            shuffle($restantes);
            foreach ($restantes as $pregunta) {
                if (count($seleccionadas) >= $cantidad) {
                    break;
                }
                $seleccionadas[] = $pregunta;
                $idsUsados[$pregunta->getId()] = true;
            }
        }

        $seleccionadas = array_slice($seleccionadas, 0, $cantidad);
        shuffle($seleccionadas);

        return $seleccionadas;
    }

    /**
     * Reordena aleatoriamente las opciones A–D y actualiza la letra correcta.
     *
     * @return array{
     *     texto: string|null,
     *     opcionA: string|null,
     *     opcionB: string|null,
     *     opcionC: string|null,
     *     opcionD: string|null,
     *     respuestaCorrecta: string,
     *     temaNombre: string|null,
     *     leyNombre: string|null,
     *     articuloLabel: string|null,
     *     retroalimentacion: string|null
     * }
     */
    private function mezclarOpcionesPreguntaParaPdf(Pregunta $pregunta): array
    {
        $opciones = [
            'A' => $pregunta->getOpcionA(),
            'B' => $pregunta->getOpcionB(),
            'C' => $pregunta->getOpcionC(),
            'D' => $pregunta->getOpcionD(),
        ];

        $correctaOriginal = strtoupper(trim((string) $pregunta->getRespuestaCorrecta()));
        if (!isset($opciones[$correctaOriginal])) {
            $correctaOriginal = 'A';
        }

        $ordenOrigen = ['A', 'B', 'C', 'D'];
        shuffle($ordenOrigen);

        $mezcladas = [];
        $nuevaCorrecta = 'A';
        foreach (['A', 'B', 'C', 'D'] as $i => $nuevaLetra) {
            $letraOrigen = $ordenOrigen[$i];
            $mezcladas[$nuevaLetra] = $opciones[$letraOrigen];
            if ($letraOrigen === $correctaOriginal) {
                $nuevaCorrecta = $nuevaLetra;
            }
        }

        $articulo = $pregunta->getArticulo();
        $articuloLabel = null;
        if ($articulo !== null) {
            $articuloLabel = method_exists($articulo, 'getNumeroCompleto')
                ? 'Art. ' . $articulo->getNumeroCompleto()
                : 'Art. ' . $articulo->getNumero();
        }

        return [
            'texto' => $pregunta->getTexto(),
            'opcionA' => $mezcladas['A'],
            'opcionB' => $mezcladas['B'],
            'opcionC' => $mezcladas['C'],
            'opcionD' => $mezcladas['D'],
            'respuestaCorrecta' => $nuevaCorrecta,
            'temaNombre' => $pregunta->getTema()?->getNombre(),
            'leyNombre' => $pregunta->getLey()?->getNombre(),
            'articuloLabel' => $articuloLabel,
            'retroalimentacion' => $pregunta->getRetroalimentacion(),
        ];
    }

    private function procesarPegarAleatorio(
        Request $request,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository,
        BloquePreguntasParser $parser,
        DificultadExamenService $dificultadExamenService,
        EntityManagerInterface $entityManager
    ): Response {
        $dificultad = (string) $request->request->get('dificultad', '');
        $bloque = (string) $request->request->get('bloque', '');
        $crudo = $request->request->all()['temas'] ?? [];
        $ids = [];
        if (is_array($crudo)) {
            foreach ($crudo as $id) {
                $id = (int) $id;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        $ids = array_values($ids);

        if (count($ids) < 2 || !$dificultadExamenService->acepta($dificultad, true)) {
            $this->addFlash('error', 'Elige al menos dos temas y la dificultad.');

            return $this->redirectToRoute($this->rutaPegado($request));
        }

        return $this->previsualizarPegado(
            $request,
            $this->filtrarPegado($bloque, 'aleatorio', 0, 0, $ids, $temaRepository, $leyRepository, $articuloRepository, $parser, $this->maximoPegado(), $entityManager),
            $bloque,
            $dificultad
        );
    }

    /**
     * @param list<int> $temaIds
     * @return array{
     *     fatal: ?string,
     *     preguntas: list<array<string, mixed>>,
     *     omitidas: list<string>,
     *     tema: ?\App\Entity\Tema,
     *     ley: ?\App\Entity\Ley,
     *     temasAleatorios: bool,
     *     nombresTemas: list<string>,
     *     temaIds: list<int>
     * }
     */
    private function filtrarPegado(
        string $bloque,
        string $modo,
        int $temaId,
        int $leyId,
        array $temaIds,
        TemaRepository $temaRepository,
        LeyRepository $leyRepository,
        ArticuloRepository $articuloRepository,
        BloquePreguntasParser $parser,
        int $maximo = 50,
        ?EntityManagerInterface $entityManager = null
    ): array {
        if ($modo === 'aleatorio') {
            return $this->filtrarPegadoAleatorio($bloque, $temaIds, $temaRepository, $articuloRepository, $parser, $maximo, $entityManager);
        }

        $tema = $temaRepository->find($temaId);
        $ley = $leyRepository->find($leyId);
        $leyDelTema = $tema && $tema->getLeyes()->exists(static fn ($i, $leyTema) => $leyTema->getId() === $leyId);
        if (!$tema || !$tema->isActivo() || !$ley || !$leyDelTema) {
            return $this->resultadoPegadoVacio('El tema o la ley seleccionados no son válidos.');
        }

        $articulos = $articuloRepository->findActivosByLey($leyId);

        $resultado = $parser->parsear($bloque, $maximo);
        $omitidas = $resultado['errores'];
        $validas = [];
        foreach ($resultado['preguntas'] as $pregunta) {
            $resuelto = $this->resolverArticuloPegado($pregunta, $ley, $articulos, $articuloRepository, $entityManager);
            if ($resuelto['error'] !== null || !$resuelto['articulo']) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': ' . ($resuelto['error'] ?? 'no se pudo asignar el artículo.');
                continue;
            }
            $articulo = $resuelto['articulo'];
            $sinArticulo = $this->esArticuloCero((string) $articulo->getNumeroCompleto());
            if (!$sinArticulo && !$this->enunciadoCitaArticulo($pregunta['texto'], $articulo)) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': el enunciado tiene que citar el artículo ' . $articulo->getNumeroCompleto() . '.';
                continue;
            }
            if (!$this->enunciadoCitaNorma($pregunta['texto'], (string) $ley->getNombre())) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': el enunciado tiene que citar la norma «' . $ley->getNombre() . '».';
                continue;
            }
            $pregunta['articuloId'] = $articulo->getId();
            $pregunta['articuloLabel'] = $sinArticulo ? 'Sin artículo' : 'Art. ' . $articulo->getNumeroCompleto();
            if (!$sinArticulo && $articulo->getNombre()) {
                $pregunta['articuloLabel'] .= ' - ' . $articulo->getNombre();
            }
            $validas[] = $pregunta;
        }

        return [
            'fatal' => null,
            'preguntas' => $validas,
            'omitidas' => $omitidas,
            'tema' => $tema,
            'ley' => $ley,
            'temasAleatorios' => false,
            'nombresTemas' => [],
            'temaIds' => [],
        ];
    }

    /**
     * @param list<int> $ids
     * @return array{
     *     fatal: ?string,
     *     preguntas: list<array<string, mixed>>,
     *     omitidas: list<string>,
     *     tema: ?\App\Entity\Tema,
     *     ley: ?\App\Entity\Ley,
     *     temasAleatorios: bool,
     *     nombresTemas: list<string>,
     *     temaIds: list<int>
     * }
     */
    private function filtrarPegadoAleatorio(
        string $bloque,
        array $ids,
        TemaRepository $temaRepository,
        ArticuloRepository $articuloRepository,
        BloquePreguntasParser $parser,
        int $maximo = 50,
        ?EntityManagerInterface $entityManager = null
    ): array {
        if (count($ids) < 2) {
            return $this->resultadoPegadoVacio('Elige al menos dos temas y la dificultad.', true, $ids);
        }

        $temas = $temaRepository->createQueryBuilder('t')
            ->leftJoin('t.leyes', 'l')
            ->addSelect('l')
            ->where('t.id IN (:ids)')
            ->andWhere('t.activo = :activo')
            ->andWhere('t.categoria = :categoria')
            ->setParameter('ids', $ids)
            ->setParameter('activo', true)
            ->setParameter('categoria', CategoriaOposicion::POLICIA)
            ->getQuery()
            ->getResult();

        $temasPorId = [];
        foreach ($temas as $tema) {
            $temasPorId[$tema->getId()] = $tema;
        }
        if (count($temasPorId) !== count($ids)) {
            return $this->resultadoPegadoVacio('Alguno de los temas seleccionados no es válido.', true, $ids);
        }

        $porNombre = [];
        $nombresTemas = [];
        foreach ($ids as $id) {
            $tema = $temasPorId[$id];
            $nombresTemas[] = (string) $tema->getNombre();
            $clave = $this->normalizarArticulo((string) $tema->getNombre());
            if ($clave === '' || isset($porNombre[$clave])) {
                return $this->resultadoPegadoVacio('Hay temas con el mismo nombre y no se puede saber a cuál pertenece cada pregunta.', true, $ids);
            }
            $porNombre[$clave] = $tema;
        }

        $resultado = $parser->parsear($bloque, $maximo);
        $omitidas = $resultado['errores'];
        $validas = [];
        $articulosPorLey = [];
        foreach ($resultado['preguntas'] as $pregunta) {
            $claveTema = $this->normalizarArticulo((string) ($pregunta['tema'] ?? ''));
            $tema = $porNombre[$claveTema] ?? null;
            if (!$tema) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': el tema «' . trim((string) ($pregunta['tema'] ?? '')) . '» no está entre los elegidos.';
                continue;
            }

            $leyes = array_values(array_filter(
                $tema->getLeyes()->toArray(),
                static fn ($ley) => $ley->isActivo()
            ));
            $nombreLey = trim((string) ($pregunta['ley'] ?? ''));
            $ley = null;
            if ($nombreLey === '' && count($leyes) === 1) {
                $ley = $leyes[0];
            } else {
                $claveLey = $this->normalizarArticulo($nombreLey);
                $coincidencias = array_values(array_filter(
                    $leyes,
                    fn ($candidata) => $this->normalizarArticulo((string) $candidata->getNombre()) === $claveLey
                ));
                if (count($coincidencias) === 1) {
                    $ley = $coincidencias[0];
                }
            }
            if (!$ley) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': la ley «' . $nombreLey . '» no pertenece al tema «' . $tema->getNombre() . '».';
                continue;
            }

            $leyId = (int) $ley->getId();
            if (!isset($articulosPorLey[$leyId])) {
                $articulosPorLey[$leyId] = $articuloRepository->findActivosByLey($leyId);
            }

            $resuelto = $this->resolverArticuloPegado($pregunta, $ley, $articulosPorLey[$leyId], $articuloRepository, $entityManager);
            if ($resuelto['error'] !== null || !$resuelto['articulo']) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': ' . ($resuelto['error'] ?? 'no se pudo asignar el artículo.');
                continue;
            }
            $articulo = $resuelto['articulo'];
            $sinArticulo = $this->esArticuloCero((string) $articulo->getNumeroCompleto());
            if (!$sinArticulo && !$this->enunciadoCitaArticulo($pregunta['texto'], $articulo)) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': el enunciado tiene que citar el artículo ' . $articulo->getNumeroCompleto() . '.';
                continue;
            }
            if (!$this->enunciadoCitaNorma($pregunta['texto'], (string) $ley->getNombre())) {
                $omitidas[] = 'Bloque ' . $pregunta['linea'] . ': el enunciado tiene que citar la norma «' . $ley->getNombre() . '».';
                continue;
            }

            $pregunta['temaId'] = $tema->getId();
            $pregunta['leyId'] = $leyId;
            $pregunta['temaNombre'] = (string) $tema->getNombre();
            $pregunta['leyNombre'] = (string) $ley->getNombre();
            $pregunta['articuloId'] = $articulo->getId();
            $pregunta['articuloLabel'] = $sinArticulo ? 'Sin artículo' : 'Art. ' . $articulo->getNumeroCompleto();
            if (!$sinArticulo && $articulo->getNombre()) {
                $pregunta['articuloLabel'] .= ' - ' . $articulo->getNombre();
            }
            $validas[] = $pregunta;
        }

        $temaCabecera = $validas !== []
            ? $temasPorId[$validas[0]['temaId']]
            : $temasPorId[$ids[0]];
        $leyCabecera = null;
        if ($validas !== []) {
            foreach ($temaCabecera->getLeyes() as $ley) {
                if ($ley->getId() === $validas[0]['leyId']) {
                    $leyCabecera = $ley;
                    break;
                }
            }
        }

        return [
            'fatal' => null,
            'preguntas' => $validas,
            'omitidas' => $omitidas,
            'tema' => $temaCabecera,
            'ley' => $leyCabecera,
            'temasAleatorios' => true,
            'nombresTemas' => $nombresTemas,
            'temaIds' => array_values($ids),
        ];
    }

    /**
     * @param list<int> $temaIds
     * @return array{
     *     fatal: ?string,
     *     preguntas: list<array<string, mixed>>,
     *     omitidas: list<string>,
     *     tema: null,
     *     ley: null,
     *     temasAleatorios: bool,
     *     nombresTemas: list<string>,
     *     temaIds: list<int>
     * }
     */
    private function resultadoPegadoVacio(string $fatal, bool $aleatorio = false, array $temaIds = []): array
    {
        return [
            'fatal' => $fatal,
            'preguntas' => [],
            'omitidas' => [],
            'tema' => null,
            'ley' => null,
            'temasAleatorios' => $aleatorio,
            'nombresTemas' => [],
            'temaIds' => array_values($temaIds),
        ];
    }

    /**
     * @param array{
     *     fatal: ?string,
     *     preguntas: list<array<string, mixed>>,
     *     omitidas: list<string>,
     *     tema: ?\App\Entity\Tema,
     *     ley: ?\App\Entity\Ley,
     *     temasAleatorios: bool,
     *     nombresTemas: list<string>,
     *     temaIds: list<int>
     * } $filtrado
     */
    private function descargarPdfPegado(PreguntasImpresion $impresion, ExamenSemanalPdf $pdf, array $filtrado, Request $request): Response
    {
        $datosExamen = $request->getSession()->get('examen_semanal_pegar');
        $nombreExamen = is_array($datosExamen) ? trim((string) ($datosExamen['nombre'] ?? '')) : '';
        if ($nombreExamen !== '') {
            $titulo = $nombreExamen;
            $subtitulo = 'Illes Balears';
        } elseif ($filtrado['temasAleatorios']) {
            $titulo = 'Preguntas';
            $subtitulo = 'Illes Balears';
        } else {
            $titulo = (string) ($filtrado['tema']?->getNombre() ?: 'Preguntas');
            $subtitulo = (string) ($filtrado['ley']?->getNombre() ?: 'Illes Balears');
        }

        return $pdf->descarga(
            $impresion->parametros($titulo, $subtitulo, $filtrado['preguntas'])
        );
    }

    /**
     * @param array{
     *     fatal: ?string,
     *     preguntas: list<array<string, mixed>>,
     *     omitidas: list<string>,
     *     tema: ?\App\Entity\Tema,
     *     ley: ?\App\Entity\Ley,
     *     temasAleatorios: bool,
     *     nombresTemas: list<string>,
     *     temaIds: list<int>
     * } $filtrado
     */
    private function previsualizarPegado(Request $request, array $filtrado, string $bloqueOriginal, string $dificultad): Response
    {
        if ($filtrado['fatal'] !== null) {
            $this->addFlash('error', $filtrado['fatal']);

            return $this->redirectToRoute($this->rutaPegado($request));
        }

        $preguntas = $filtrado['preguntas'];
        $tema = $filtrado['tema'];
        $ley = $filtrado['ley'];
        $primera = $preguntas[0] ?? null;
        $temaId = (int) ($primera['temaId'] ?? $tema?->getId() ?? 0);
        $leyId = (int) ($primera['leyId'] ?? $ley?->getId() ?? 0);
        $articuloId = (int) ($primera['articuloId'] ?? 0);

        $session = $request->getSession();
        $datosExamen = $session->get('examen_semanal_pegar');
        $esExamen = is_array($datosExamen) && ($datosExamen['tipo'] ?? '') === 'general';
        if ($esExamen) {
            $session->set('examen_semanal_bloque', $bloqueOriginal);
        }
        $session->set('preguntas_csv', $preguntas);
        $session->set('preguntas_csv_tema', $temaId);
        $session->set('preguntas_csv_ley', $leyId);
        $session->set('preguntas_csv_articulo', $articuloId);
        $session->set('preguntas_csv_dificultad', $dificultad);
        $session->set('preguntas_csv_origen', $esExamen ? 'pegar_examen' : 'pegar');
        $session->set('preguntas_csv_modo', $filtrado['temasAleatorios'] ? 'aleatorio' : 'unico');
        $session->set('preguntas_csv_temas', $filtrado['temaIds']);

        return $this->render('pregunta/preview_csv.html.twig', [
            'preguntas' => $preguntas,
            'tema' => $tema,
            'ley' => $ley,
            'articulo' => null,
            'articuloIndicado' => true,
            'temasAleatorios' => $filtrado['temasAleatorios'],
            'nombresTemas' => $filtrado['nombresTemas'],
            'dificultad' => $dificultad,
            'total' => count($preguntas),
            'volver' => $esExamen ? 'app_examen_semanal_pegar' : 'app_pregunta_pegar',
            'titulo' => $esExamen ? 'Previsualizar examen semanal' : 'Previsualizar preguntas pegadas',
            'editable' => true,
            'bloqueTexto' => $bloqueOriginal,
            'omitidas' => $filtrado['omitidas'],
            'examenPegado' => $esExamen ? $datosExamen : null,
        ]);
    }

    /**
     * @param list<string> $omitidas
     */
    private function textoOmitidas(array $omitidas): string
    {
        $mensaje = 'Se han dejado fuera ' . count($omitidas) . " pregunta(s):\n";
        $mensaje .= implode("\n", array_slice($omitidas, 0, 10));
        if (count($omitidas) > 10) {
            $mensaje .= "\n... y " . (count($omitidas) - 10) . ' más.';
        }

        return $mensaje;
    }

    /**
     * @param array<string, mixed> $pregunta
     * @param list<Articulo> $articulos
     * @return array{articulo: ?Articulo, error: ?string}
     */
    private function resolverArticuloPegado(
        array $pregunta,
        Ley $ley,
        array &$articulos,
        ArticuloRepository $articuloRepository,
        ?EntityManagerInterface $entityManager
    ): array {
        $indicado = (string) $pregunta['articulo'];
        if ($this->esArticuloCero($indicado)) {
            $articulo = $this->articuloCero($ley, $articulos, $articuloRepository, $entityManager);
            if (!$articulo) {
                return ['articulo' => null, 'error' => 'no se pudo dejar la pregunta sin artículo en «' . $ley->getNombre() . '».'];
            }

            return ['articulo' => $articulo, 'error' => null];
        }

        if ($articulos === []) {
            return ['articulo' => null, 'error' => 'la ley «' . $ley->getNombre() . '» no tiene artículos activos.'];
        }

        $articulo = $this->buscarArticuloIndicado($indicado, $articulos);
        if (!$articulo) {
            return ['articulo' => null, 'error' => 'no existe el artículo «' . $indicado . '» en «' . $ley->getNombre() . '».'];
        }

        return ['articulo' => $articulo, 'error' => null];
    }

    /**
     * @param list<Articulo> $articulos
     */
    private function articuloCero(
        Ley $ley,
        array &$articulos,
        ArticuloRepository $articuloRepository,
        ?EntityManagerInterface $entityManager
    ): ?Articulo {
        foreach ($articulos as $articulo) {
            if ($this->esArticuloCero((string) $articulo->getNumeroCompleto())) {
                return $articulo;
            }
        }

        foreach ($articuloRepository->findBy(['ley' => $ley, 'numero' => 0]) as $articulo) {
            if ($this->esArticuloCero((string) $articulo->getNumeroCompleto())) {
                $articulos[] = $articulo;

                return $articulo;
            }
        }

        if (!$entityManager) {
            return null;
        }

        $articulo = new Articulo();
        $articulo->setNumero(0);
        $articulo->setSufijo(null);
        $articulo->setActivo(true);
        $articulo->setLey($ley);
        $entityManager->persist($articulo);
        $entityManager->flush();
        $articulos[] = $articulo;

        return $articulo;
    }

    private function esArticuloCero(string $indicado): bool
    {
        return $this->normalizarArticulo($indicado) === '0';
    }

    /**
     * @param list<\App\Entity\Articulo> $articulos
     */
    private function buscarArticuloIndicado(string $indicado, array $articulos): ?\App\Entity\Articulo
    {
        $clave = $this->normalizarArticulo($indicado);
        if ($clave === '') {
            return null;
        }

        $exactos = [];
        $compactos = [];
        foreach ($articulos as $articulo) {
            $numero = $this->normalizarArticulo($articulo->getNumeroCompleto());
            if ($numero === $clave) {
                $exactos[] = $articulo;
            }
            if (str_replace(' ', '', $numero) === str_replace(' ', '', $clave)) {
                $compactos[] = $articulo;
            }
        }
        if (count($exactos) === 1) {
            return $exactos[0];
        }
        if (count($compactos) === 1) {
            return $compactos[0];
        }

        return null;
    }

    private function enunciadoCitaArticulo(string $texto, \App\Entity\Articulo $articulo): bool
    {
        $numero = (string) $articulo->getNumero();
        if (!preg_match('/(?<!\d)' . preg_quote($numero, '/') . '(?!\d)/u', $texto)) {
            return false;
        }

        $sufijo = trim((string) $articulo->getSufijo());
        if ($sufijo !== '' && !str_contains(mb_strtolower($texto), mb_strtolower($sufijo))) {
            return false;
        }

        return true;
    }

    private function enunciadoCitaNorma(string $texto, string $nombreLey): bool
    {
        $ley = $this->normalizarArticulo($nombreLey);
        if ($ley === '') {
            return false;
        }

        return str_contains($this->normalizarArticulo($texto), $ley);
    }

    private function normalizarArticulo(string $valor): string
    {
        $valor = mb_strtolower(trim($valor));
        $valor = str_replace(['á', 'é', 'í', 'ó', 'ú'], ['a', 'e', 'i', 'o', 'u'], $valor);
        $valor = preg_replace('/^(articulo|art\.?)\s*/u', '', $valor) ?? $valor;
        $valor = str_replace(['.', ',', 'º', '°'], ' ', $valor);
        $valor = preg_replace('/\s+/u', ' ', $valor) ?? $valor;

        return trim($valor);
    }

    private function rutaOrigenPreguntas(Request $request): string
    {
        return match ($request->getSession()->get('preguntas_csv_origen')) {
            'pegar_examen' => 'app_examen_semanal_pegar',
            'pegar' => 'app_pregunta_pegar',
            default => 'app_pregunta_new_csv',
        };
    }

    private function renderPegar(
        TemaRepository $temaRepository,
        Request $request,
        bool $paraExamen,
        ?GrupoRepository $grupoRepository = null,
        ?UserRepository $userRepository = null
    ): Response {
        $temas = $temaRepository->createQueryBuilder('t')
            ->leftJoin('t.leyes', 'l')
            ->addSelect('l')
            ->andWhere('t.activo = :activo')
            ->andWhere('t.categoria = :categoria')
            ->setParameter('activo', true)
            ->setParameter('categoria', CategoriaOposicion::POLICIA)
            ->orderBy('t.nombre', 'ASC')
            ->getQuery()
            ->getResult();

        $temasDatos = [];
        foreach ($temas as $tema) {
            $leyes = [];
            foreach ($tema->getLeyes() as $ley) {
                if (!$ley->isActivo()) {
                    continue;
                }
                $leyes[] = [
                    'id' => $ley->getId(),
                    'nombre' => (string) $ley->getNombre(),
                ];
            }
            usort($leyes, static fn (array $a, array $b): int => strcasecmp($a['nombre'], $b['nombre']));
            $temasDatos[] = [
                'id' => $tema->getId(),
                'nombre' => (string) $tema->getNombre(),
                'leyes' => $leyes,
            ];
        }
        usort($temasDatos, static fn (array $a, array $b): int => strnatcasecmp($a['nombre'], $b['nombre']));

        $datos = $request->getSession()->get('examen_semanal_pegar');
        $datosExamen = $paraExamen && is_array($datos) && ($datos['tipo'] ?? '') === 'general' ? $datos : null;

        return $this->render('pregunta/pegar.html.twig', [
            'temas' => $temas,
            'temasDatos' => $temasDatos,
            'paraExamen' => $paraExamen,
            'cantidadPreguntas' => ExamenSemanalDesdePegado::CANTIDAD,
            'tituloPagina' => $paraExamen ? 'Examen semanal desde el prompt' : 'Pegar preguntas',
            'rutaCancelar' => $paraExamen ? 'app_examen_semanal_new' : 'app_pregunta_index',
            'grupos' => $paraExamen && $grupoRepository ? $grupoRepository->findBy([], ['nombre' => 'ASC']) : [],
            'alumnos' => $paraExamen && $userRepository ? $userRepository->findAlumnosActivos() : [],
            'datosExamen' => $datosExamen,
            'bloqueInicial' => $paraExamen ? (string) $request->getSession()->get('examen_semanal_bloque', '') : '',
        ]);
    }

    private function prepararDestinoExamen(Request $request, ExamenSemanalDesdePegado $servicio, string $tipo): ?Response
    {
        $session = $request->getSession();
        $claveOrigen = $tipo === 'municipal' ? 'preguntas_municipal_csv_origen' : 'preguntas_csv_origen';
        $ruta = $tipo === 'municipal' ? 'app_examen_semanal_pegar_municipal' : 'app_examen_semanal_pegar';

        if ((string) $request->request->get('destino') !== 'examen') {
            $datos = $session->get('examen_semanal_pegar');
            if (is_array($datos) && ($datos['tipo'] ?? '') === $tipo) {
                $session->remove('examen_semanal_pegar');
                if ($session->get($claveOrigen) === 'pegar_examen') {
                    $session->remove($claveOrigen);
                }
            }

            return null;
        }

        $resultado = $servicio->validar($tipo, [
            'nombre' => (string) $request->request->get('nombre', ''),
            'descripcion' => (string) $request->request->get('descripcion', ''),
            'fechaApertura' => (string) $request->request->get('fechaApertura', ''),
            'fechaCierre' => (string) $request->request->get('fechaCierre', ''),
            'grupoId' => $this->grupoIdDesdeRequest($request),
            'alumnoId' => $this->alumnoIdDesdeRequest($request),
            'dificultad' => (string) $request->request->get('dificultad', ''),
        ]);
        $borradorId = $request->request->getInt('borrador_id');
        if ($borradorId > 0) {
            $resultado['datos']['borradorId'] = $borradorId;
        }
        $session->set('examen_semanal_pegar', $resultado['datos']);
        if ($resultado['error'] !== null) {
            $this->addFlash('error', $resultado['error']);

            return $this->redirectToRoute($ruta);
        }

        $session->set($claveOrigen, 'pegar_examen');

        return null;
    }

    private function rutaPegado(Request $request): string
    {
        if ((string) $request->request->get('destino') === 'examen') {
            return 'app_examen_semanal_pegar';
        }
        $datos = $request->getSession()->get('examen_semanal_pegar');
        if (is_array($datos) && ($datos['tipo'] ?? '') === 'general') {
            return 'app_examen_semanal_pegar';
        }

        return 'app_pregunta_pegar';
    }

    private function grupoIdDesdeRequest(Request $request): int
    {
        $grupo = $request->request->get('grupo');

        return is_numeric($grupo) ? (int) $grupo : 0;
    }

    private function alumnoIdDesdeRequest(Request $request): int
    {
        $alumno = $request->request->get('alumno');

        return is_numeric($alumno) ? (int) $alumno : 0;
    }

    private function maximoPegado(): int
    {
        return ExamenSemanalDesdePegado::CANTIDAD;
    }

    /**
     * @param list<string> $omitidas
     * @param array<string, mixed> $meta
     */
    private function guardarBorradorPegado(
        Request $request,
        ExamenSemanalDesdePegado $servicio,
        string $tipo,
        string $bloque,
        int $validas,
        array $omitidas,
        array $meta
    ): Response {
        $session = $request->getSession();
        $datos = $session->get('examen_semanal_pegar');
        $usuario = $this->getUser();
        $ruta = $tipo === 'municipal' ? 'app_examen_semanal_pegar_municipal' : 'app_examen_semanal_pegar';
        $claveDificultad = $tipo === 'municipal' ? 'preguntas_municipal_csv_dificultad' : 'preguntas_csv_dificultad';
        if (!is_array($datos) || ($datos['tipo'] ?? '') !== $tipo || !$usuario instanceof User) {
            $this->addFlash('error', 'Faltan los datos del examen semanal. Vuelve a empezar.');

            return $this->redirectToRoute($ruta);
        }

        $datos['dificultad'] = (string) $session->get($claveDificultad, $datos['dificultad'] ?? '');
        try {
            $examen = $servicio->guardarBorrador($usuario, $datos, $bloque, $meta, $validas);
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute($ruta);
        }

        $datos['borradorId'] = $examen->getId();
        $session->set('examen_semanal_pegar', $datos);
        $session->set('examen_semanal_bloque', $bloque);
        if ($omitidas !== []) {
            $this->addFlash('warning', $this->textoOmitidas($omitidas));
        }
        $this->addFlash('success', sprintf(
            'Borrador «%s» guardado con la última versión de las preguntas (%d válidas). Los alumnos no lo verán hasta que lo publiques.',
            $examen->getNombre(),
            $validas
        ));

        return $this->redirectToRoute('app_examen_semanal_index');
    }
}

