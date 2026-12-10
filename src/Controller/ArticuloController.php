<?php

namespace App\Controller;

use App\Entity\Articulo;
use App\Entity\Pregunta;
use App\Http\Consulta;
use App\Form\ArticuloType;
use App\Repository\ArticuloRepository;
use App\Repository\LeyRepository;
use App\Repository\MensajeArticuloRepository;
use App\Service\ReformulacionPreguntas;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/articulo')]
#[IsGranted('ROLE_PROFESOR')]
class ArticuloController extends AbstractController
{
    public function __construct(
        private KernelInterface $kernel
    ) {
    }
    #[Route('/', name: 'app_articulo_index', methods: ['GET'])]
    public function index(
        ArticuloRepository $articuloRepository, 
        LeyRepository $leyRepository, 
        MensajeArticuloRepository $mensajeArticuloRepository,
        Request $request
    ): Response {
        $search = trim($request->query->get('search', ''));
        $leyId = Consulta::entero($request->query, 'ley');
        $numero = trim($request->query->get('numero', ''));

        // Parámetros de paginación
        $itemsPerPage = 20; // Número de artículos por página
        $page = max(1, $request->query->getInt('page', 1));

        // Obtener todas las leyes ordenadas por nombre
        $leyes = $leyRepository->findAllOrderedByNombre();

        // Obtener total de artículos con filtros (sin cargar entidades)
        $totalItems = $articuloRepository->countConFiltros(
            $leyId > 0 ? $leyId : null,
            !empty($search) ? $search : null,
            !empty($numero) ? $numero : null,
            null // null = todos los estados (activos e inactivos)
        );

        // Calcular paginación
        $totalPages = max(1, ceil($totalItems / $itemsPerPage));
        $page = min($page, $totalPages); // Asegurar que la página no exceda el total
        
        // Obtener los items de la página actual usando paginación SQL
        $offset = ($page - 1) * $itemsPerPage;
        $articulosPaginated = $articuloRepository->buscarConFiltrosPaginated(
            $leyId > 0 ? $leyId : null,
            !empty($search) ? $search : null,
            !empty($numero) ? $numero : null,
            null, // null = todos los estados (activos e inactivos)
            $offset,
            $itemsPerPage
        );

        // Obtener contadores de mensajes para todos los artículos de la página en una sola consulta
        $articulosIds = array_map(function($articulo) {
            return $articulo->getId();
        }, $articulosPaginated);
        $contadoresMensajes = $mensajeArticuloRepository->countMensajesPrincipalesPorArticulos($articulosIds);

        return $this->render('articulo/index.html.twig', [
            'articulos' => $articulosPaginated,
            'leyes' => $leyes,
            'search' => $search,
            'leySeleccionada' => $leyId,
            'numero' => $numero,
            'contadoresMensajes' => $contadoresMensajes,
            'currentPage' => $page,
            'totalPages' => $totalPages,
            'totalItems' => $totalItems,
            'itemsPerPage' => $itemsPerPage,
        ]);
    }

    #[Route('/new', name: 'app_articulo_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager, SluggerInterface $slugger): Response
    {
        $articulo = new Articulo();
        $form = $this->createForm(ArticuloType::class, $articulo);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile $videoFile */
            $videoFile = $form->get('videoFile')->getData();
            
            if ($videoFile) {
                $originalFilename = pathinfo($videoFile->getClientOriginalName(), PATHINFO_FILENAME);
                $safeFilename = $slugger->slug($originalFilename);
                $newFilename = $safeFilename . '-' . uniqid() . '.' . $videoFile->guessExtension();
                
                try {
                    $videoFile->move(
                        $this->kernel->getProjectDir() . '/public/videos',
                        $newFilename
                    );
                    $articulo->setVideo('/videos/' . $newFilename);
                } catch (FileException $e) {
                    $this->addFlash('error', 'Error al subir el video: ' . $e->getMessage());
                }
            }
            
            $entityManager->persist($articulo);
            $entityManager->flush();

            $this->addFlash('success', 'Artículo creado correctamente.');
            return $this->redirectToRoute('app_articulo_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('articulo/new.html.twig', [
            'articulo' => $articulo,
            'form' => $form,
        ]);
    }

    #[Route('/{id}', name: 'app_articulo_show', methods: ['GET'])]
    public function show(
        Articulo $articulo,
        ArticuloRepository $articuloRepository,
        MensajeArticuloRepository $mensajeArticuloRepository,
        Request $request
    ): Response {
        // Obtener parámetros de filtro de la query string
        $filtros = [];
        if ($request->query->get('search')) {
            $filtros['search'] = $request->query->get('search');
        }
        if (Consulta::entero($request->query, 'ley') > 0) {
            $filtros['ley'] = Consulta::entero($request->query, 'ley');
        }
        if ($request->query->get('numero')) {
            $filtros['numero'] = $request->query->get('numero');
        }
        // Mantener la página actual
        $page = $request->query->getInt('page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        $mensajes = $mensajeArticuloRepository->findMensajesPrincipales($articulo);
        $totalMensajes = count($mensajes);
        $totalPreguntas = $articuloRepository->countPreguntasAsociadas($articulo);
        
        return $this->render('articulo/show.html.twig', [
            'articulo' => $articulo,
            'mensajes' => $mensajes,
            'totalMensajes' => $totalMensajes,
            'totalPreguntas' => $totalPreguntas,
            'filtros' => $filtros,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_articulo_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Articulo $articulo, EntityManagerInterface $entityManager, SluggerInterface $slugger): Response
    {
        $form = $this->createForm(ArticuloType::class, $articulo);
        $form->handleRequest($request);

        // Obtener parámetros de filtro de la query string o del request anterior
        $filtros = [];
        $search = $request->query->get('search') ?? $request->request->get('filtro_search');
        $ley = Consulta::entero($request->query, 'ley') ?: Consulta::entero($request->request, 'filtro_ley');
        $numero = $request->query->get('numero') ?? $request->request->get('filtro_numero');
        
        if ($search) {
            $filtros['search'] = $search;
        }
        if ($ley > 0) {
            $filtros['ley'] = $ley;
        }
        if ($numero) {
            $filtros['numero'] = $numero;
        }
        // Mantener la página actual
        $page = $request->query->getInt('page') ?: $request->request->getInt('filtro_page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var UploadedFile $videoFile */
            $videoFile = $form->get('videoFile')->getData();
            
            if ($videoFile) {
                // Eliminar video anterior si existe
                if ($articulo->getVideo() && file_exists($this->kernel->getProjectDir() . '/public' . $articulo->getVideo())) {
                    unlink($this->kernel->getProjectDir() . '/public' . $articulo->getVideo());
                }
                
                $originalFilename = pathinfo($videoFile->getClientOriginalName(), PATHINFO_FILENAME);
                $safeFilename = $slugger->slug($originalFilename);
                $newFilename = $safeFilename . '-' . uniqid() . '.' . $videoFile->guessExtension();
                
                try {
                    $videoFile->move(
                        $this->kernel->getProjectDir() . '/public/videos',
                        $newFilename
                    );
                    $articulo->setVideo('/videos/' . $newFilename);
                } catch (FileException $e) {
                    $this->addFlash('error', 'Error al subir el video: ' . $e->getMessage());
                }
            }
            
            $entityManager->flush();

            $this->addFlash('success', 'Artículo actualizado correctamente.');
            return $this->redirectToRoute('app_articulo_index', $filtros, Response::HTTP_SEE_OTHER);
        }

        return $this->render('articulo/edit.html.twig', [
            'articulo' => $articulo,
            'form' => $form,
            'filtros' => $filtros,
        ]);
    }

    #[Route('/{id}/toggle-activo', name: 'app_articulo_toggle_activo', methods: ['POST'])]
    public function toggleActivo(Articulo $articulo, EntityManagerInterface $entityManager, Request $request): Response
    {
        // Obtener parámetros de filtro de la query string
        $filtros = [];
        if ($request->query->get('search')) {
            $filtros['search'] = $request->query->get('search');
        }
        if (Consulta::entero($request->query, 'ley') > 0) {
            $filtros['ley'] = Consulta::entero($request->query, 'ley');
        }
        if ($request->query->get('numero')) {
            $filtros['numero'] = $request->query->get('numero');
        }
        // Mantener la página actual
        $page = $request->query->getInt('page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        if ($this->isCsrfTokenValid('toggle'.$articulo->getId(), $request->getPayload()->getString('_token'))) {
            $articulo->setActivo(!$articulo->isActivo());
            $entityManager->flush();

            $estado = $articulo->isActivo() ? 'activado' : 'desactivado';
            $this->addFlash('success', "El artículo '{$articulo->getNumeroCompleto()}' ha sido {$estado} correctamente.");
        }

        if ($request->query->get('return') === 'show') {
            return $this->redirectToRoute('app_articulo_show', ['id' => $articulo->getId()] + $filtros, Response::HTTP_SEE_OTHER);
        }

        return $this->redirectToRoute('app_articulo_index', $filtros, Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}', name: 'app_articulo_delete', methods: ['POST'])]
    public function delete(
        Request $request,
        Articulo $articulo,
        ArticuloRepository $articuloRepository,
        EntityManagerInterface $entityManager
    ): Response {
        // Obtener parámetros de filtro de la query string
        $filtros = [];
        if ($request->query->get('search')) {
            $filtros['search'] = $request->query->get('search');
        }
        if (Consulta::entero($request->query, 'ley') > 0) {
            $filtros['ley'] = Consulta::entero($request->query, 'ley');
        }
        if ($request->query->get('numero')) {
            $filtros['numero'] = $request->query->get('numero');
        }
        // Mantener la página actual
        $page = $request->query->getInt('page', 1);
        if ($page > 1) {
            $filtros['page'] = $page;
        }

        if ($this->isCsrfTokenValid('delete'.$articulo->getId(), $request->getPayload()->get('_token'))) {
            $totalPreguntas = $articuloRepository->countPreguntasAsociadas($articulo);

            if ($totalPreguntas > 0) {
                $this->addFlash(
                    'error',
                    "No se puede eliminar este artículo porque tiene {$totalPreguntas} pregunta(s) asociada(s) (exámenes, historial, etc.). Desactívalo en su lugar: dejará de mostrarse en la app pero se conservará para las preguntas existentes."
                );

                return $this->redirectToRoute('app_articulo_show', ['id' => $articulo->getId()] + $filtros, Response::HTTP_SEE_OTHER);
            }

            $entityManager->remove($articulo);
            $entityManager->flush();
            $this->addFlash('success', 'Artículo eliminado correctamente.');
        }

        return $this->redirectToRoute('app_articulo_index', $filtros, Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/reformular', name: 'app_articulo_reformular', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function reformular(Request $request, Articulo $articulo, ReformulacionPreguntas $reformulacion): Response
    {
        $preguntas = $this->preguntasOrdenadas($articulo);
        $datos = $this->datosReformulacion($preguntas);
        $nombreArticulo = 'Art. ' . $articulo->getNumeroCompleto();
        if ($articulo->getNombre()) {
            $nombreArticulo .= ' - ' . $articulo->getNombre();
        }
        $promptInicial = $reformulacion->prompt(
            (string) $articulo->getLey()?->getNombre(),
            $nombreArticulo,
            $datos,
            (string) $articulo->getTextoLegal()
        );
        $prompt = $promptInicial;
        $respuesta = '';
        $resultado = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('reformular' . $articulo->getId(), (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $prompt = (string) $request->request->get('prompt', $promptInicial);
            $respuesta = (string) $request->request->get('respuesta', '');
            $resultado = $this->vistaReformulacion($reformulacion->interpretar($respuesta, array_keys($datos)), $preguntas);
        }

        return $this->render('articulo/reformular.html.twig', [
            'articulo' => $articulo,
            'totalPreguntas' => count($preguntas),
            'prompt' => $prompt,
            'respuesta' => $respuesta,
            'resultado' => $resultado,
        ]);
    }

    #[Route('/{id}/reformular/aplicar', name: 'app_articulo_reformular_aplicar', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function aplicarReformulacion(
        Request $request,
        Articulo $articulo,
        ReformulacionPreguntas $reformulacion,
        EntityManagerInterface $entityManager
    ): Response {
        if (!$this->isCsrfTokenValid('reformular' . $articulo->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $preguntas = $this->preguntasOrdenadas($articulo);
        $datos = $this->datosReformulacion($preguntas);
        $prompt = (string) $request->request->get('prompt', '');
        $respuesta = (string) $request->request->get('respuesta', '');
        $interpretado = $reformulacion->interpretar($respuesta, array_keys($datos));

        if ($interpretado['preguntas'] === []) {
            $this->addFlash('error', 'No hay preguntas válidas para actualizar.');

            return $this->render('articulo/reformular.html.twig', [
                'articulo' => $articulo,
                'totalPreguntas' => count($preguntas),
                'prompt' => $prompt,
                'respuesta' => $respuesta,
                'resultado' => $this->vistaReformulacion($interpretado, $preguntas),
            ]);
        }

        $porId = [];
        foreach ($preguntas as $pregunta) {
            $porId[$pregunta->getId()] = $pregunta;
        }

        $actualizadas = 0;
        foreach ($interpretado['preguntas'] as $nueva) {
            $pregunta = $porId[$nueva['id']] ?? null;
            if (!$pregunta instanceof Pregunta) {
                continue;
            }
            $pregunta->setTexto($nueva['texto']);
            $pregunta->setOpcionA($nueva['opcionA']);
            $pregunta->setOpcionB($nueva['opcionB']);
            $pregunta->setOpcionC($nueva['opcionC']);
            $pregunta->setOpcionD($nueva['opcionD']);
            $pregunta->setRespuestaCorrecta($nueva['respuestaCorrecta']);
            $pregunta->setRetroalimentacion($nueva['retroalimentacion'] !== '' ? $nueva['retroalimentacion'] : null);
            ++$actualizadas;
        }

        $textoGuardado = false;
        if ($request->request->get('guardar_texto') === '1') {
            $nuevoTexto = $reformulacion->textoLegalDelPrompt($prompt);
            $actual = $reformulacion->textoPlano($articulo->getTextoLegal());
            if ($nuevoTexto !== '' && $nuevoTexto !== $actual && !str_starts_with($nuevoTexto, '(pega aquí')) {
                $articulo->setTextoLegal(nl2br(htmlspecialchars($nuevoTexto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')));
                $textoGuardado = true;
            }
        }

        $entityManager->flush();

        $mensaje = $actualizadas === 1
            ? 'Se ha actualizado 1 pregunta.'
            : 'Se han actualizado ' . $actualizadas . ' preguntas.';
        if ($textoGuardado) {
            $mensaje .= ' También se ha guardado el texto legal nuevo.';
        }
        if ($interpretado['ausentes'] !== []) {
            $mensaje .= ' ' . count($interpretado['ausentes']) . ' no venían en la respuesta y se han dejado igual.';
        }
        $this->addFlash('success', $mensaje);

        return $this->redirectToRoute('app_articulo_show', ['id' => $articulo->getId()], Response::HTTP_SEE_OTHER);
    }

    /**
     * @return list<Pregunta>
     */
    private function preguntasOrdenadas(Articulo $articulo): array
    {
        $preguntas = $articulo->getPreguntas()->toArray();
        usort($preguntas, static fn (Pregunta $a, Pregunta $b): int => ($a->getId() ?? 0) <=> ($b->getId() ?? 0));

        return $preguntas;
    }

    /**
     * @param list<Pregunta> $preguntas
     * @return array<int, array{id: int, texto: string, opcionA: string, opcionB: string, opcionC: string, opcionD: string, respuestaCorrecta: string, retroalimentacion: string}>
     */
    private function datosReformulacion(array $preguntas): array
    {
        $datos = [];
        foreach ($preguntas as $pregunta) {
            $id = $pregunta->getId();
            if ($id === null) {
                continue;
            }
            $datos[$id] = [
                'id' => $id,
                'texto' => (string) $pregunta->getTexto(),
                'opcionA' => (string) $pregunta->getOpcionA(),
                'opcionB' => (string) $pregunta->getOpcionB(),
                'opcionC' => (string) $pregunta->getOpcionC(),
                'opcionD' => (string) $pregunta->getOpcionD(),
                'respuestaCorrecta' => (string) $pregunta->getRespuestaCorrecta(),
                'retroalimentacion' => (string) $pregunta->getRetroalimentacion(),
            ];
        }

        return $datos;
    }

    /**
     * @param array{preguntas: list<array<string, mixed>>, errores: list<string>, ausentes: list<int>} $interpretado
     * @param list<Pregunta> $preguntas
     * @return array{comparaciones: list<array{id: int, antes: array<string, mixed>, despues: array<string, mixed>}>, errores: list<string>, ausentes: list<int>}
     */
    private function vistaReformulacion(array $interpretado, array $preguntas): array
    {
        $porId = [];
        foreach ($preguntas as $pregunta) {
            $id = $pregunta->getId();
            if ($id !== null) {
                $porId[$id] = $pregunta;
            }
        }

        $comparaciones = [];
        foreach ($interpretado['preguntas'] as $despues) {
            $antes = $porId[$despues['id']] ?? null;
            if (!$antes instanceof Pregunta) {
                continue;
            }
            $comparaciones[] = [
                'id' => $despues['id'],
                'antes' => [
                    'texto' => $antes->getTexto(),
                    'opcionA' => $antes->getOpcionA(),
                    'opcionB' => $antes->getOpcionB(),
                    'opcionC' => $antes->getOpcionC(),
                    'opcionD' => $antes->getOpcionD(),
                    'respuestaCorrecta' => $antes->getRespuestaCorrecta(),
                    'retroalimentacion' => $antes->getRetroalimentacion(),
                ],
                'despues' => $despues,
            ];
        }

        return [
            'comparaciones' => $comparaciones,
            'errores' => $interpretado['errores'],
            'ausentes' => $interpretado['ausentes'],
        ];
    }
}

