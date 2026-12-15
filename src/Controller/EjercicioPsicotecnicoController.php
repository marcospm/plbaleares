<?php

namespace App\Controller;

use App\Entity\DificultadPsicotecnico;
use App\Http\EnteroDePeticion;
use App\Entity\EjercicioPsicotecnico;
use App\Form\EjercicioPsicotecnicoType;
use App\Repository\DificultadPsicotecnicoRepository;
use App\Repository\EjercicioPsicotecnicoRepository;
use App\Repository\MensajeEjercicioPsicotecnicoRepository;
use App\Service\BloqueEjerciciosPsicotecnico;
use App\Service\ExtractorPdfPsicotecnico;
use App\Service\TiposEjercicioPsicotecnico;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/psicotecnico/ejercicio')]
#[IsGranted('ROLE_ADMIN')]
class EjercicioPsicotecnicoController extends AbstractController
{
    private const POR_PAGINA = 30;
    private const SESION_LOTE = 'ejercicios_psicotecnico_lote';

    #[Route('/', name: 'app_ejercicio_psicotecnico_index', methods: ['GET'])]
    public function index(
        Request $request,
        EjercicioPsicotecnicoRepository $ejercicioRepository,
        DificultadPsicotecnicoRepository $dificultadRepository,
        TiposEjercicioPsicotecnico $tipos,
    ): Response {
        $tipo = $request->query->getString('tipo');
        if (!$tipos->es($tipo)) {
            $tipo = '';
        }
        $dificultadId = EnteroDePeticion::opcional($request->query, 'dificultad');
        $texto = trim($request->query->getString('q'));
        $total = $ejercicioRepository->contar($tipo !== '' ? $tipo : null, $dificultadId > 0 ? $dificultadId : null, $texto);
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA));
        $pagina = min(max(1, $request->query->getInt('pagina', 1)), $paginas);

        return $this->render('psicotecnico/ejercicio_index.html.twig', [
            'ejercicios' => $ejercicioRepository->buscar(
                $tipo !== '' ? $tipo : null,
                $dificultadId > 0 ? $dificultadId : null,
                $texto,
                $pagina,
                self::POR_PAGINA,
            ),
            'tipos' => $tipos->todos(),
            'dificultades' => $dificultadRepository->findOrdenadas(),
            'tipo' => $tipo,
            'dificultadId' => $dificultadId,
            'q' => $texto,
            'pagina' => $pagina,
            'paginas' => $paginas,
            'total' => $total,
        ]);
    }

    #[Route('/new', name: 'app_ejercicio_psicotecnico_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $entityManager): Response
    {
        $ejercicio = new EjercicioPsicotecnico();
        $ejercicio->setActivo(true);
        $form = $this->createForm(EjercicioPsicotecnicoType::class, $ejercicio);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($ejercicio);
            $entityManager->flush();
            $this->addFlash('success', 'Ejercicio guardado. Entrará en los tests de su tipo y su dificultad.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_index');
        }

        return $this->render('psicotecnico/ejercicio_form.html.twig', [
            'form' => $form,
            'titulo' => 'Nuevo ejercicio',
        ]);
    }

    #[Route('/{id}/edit', name: 'app_ejercicio_psicotecnico_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(
        Request $request,
        EjercicioPsicotecnico $ejercicio,
        EntityManagerInterface $entityManager,
        MensajeEjercicioPsicotecnicoRepository $mensajesEjercicio,
    ): Response
    {
        if (!$request->isMethod('POST')) {
            $ejercicio->setActivo(true);
        }
        $form = $this->createForm(EjercicioPsicotecnicoType::class, $ejercicio);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();
            $this->addFlash('success', 'Ejercicio actualizado.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_index');
        }

        $reportes = $mensajesEjercicio->findMensajesPrincipales($ejercicio);

        return $this->render('psicotecnico/ejercicio_form.html.twig', [
            'form' => $form,
            'titulo' => 'Editar ejercicio',
            'ejercicio' => $ejercicio,
            'mensajes' => $reportes,
        ]);
    }

    #[Route('/eliminar', name: 'app_ejercicio_psicotecnico_eliminar', methods: ['POST'])]
    public function eliminarSeleccion(Request $request, EntityManagerInterface $entityManager, EjercicioPsicotecnicoRepository $ejercicios): Response
    {
        $volver = $this->redirectToRoute('app_ejercicio_psicotecnico_index', $this->filtrosDelListado($request));
        if (!$this->isCsrfTokenValid('ejercicios_psico_eliminar', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'No se ha podido eliminar. Vuelve a intentarlo.');

            return $volver;
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn (mixed $id): int => (int) $id, $request->getPayload()->all('ids')),
            static fn (int $id): bool => $id > 0,
        )));
        if ($ids === []) {
            $this->addFlash('error', 'Selecciona al menos un ejercicio.');

            return $volver;
        }

        $seleccionados = $ejercicios->findBy(['id' => $ids]);
        foreach ($seleccionados as $ejercicio) {
            $entityManager->remove($ejercicio);
        }
        $entityManager->flush();
        $cantidad = count($seleccionados);
        $this->addFlash('success', $cantidad === 1 ? 'Ejercicio eliminado.' : $cantidad.' ejercicios eliminados.');

        return $volver;
    }

    /**
     * @return array<string, int|string>
     */
    private function filtrosDelListado(Request $request): array
    {
        $filtros = [];
        $pagina = $request->request->getInt('pagina');
        if ($pagina > 1) {
            $filtros['pagina'] = $pagina;
        }
        $texto = trim($request->request->getString('q'));
        if ($texto !== '') {
            $filtros['q'] = $texto;
        }
        $tipo = $request->request->getString('tipo');
        if ($tipo !== '') {
            $filtros['tipo'] = $tipo;
        }
        $dificultad = EnteroDePeticion::opcional($request->request, 'dificultad');
        if ($dificultad > 0) {
            $filtros['dificultad'] = $dificultad;
        }

        return $filtros;
    }

    #[Route('/{id}', name: 'app_ejercicio_psicotecnico_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, EjercicioPsicotecnico $ejercicio, EntityManagerInterface $entityManager): Response
    {
        if (!$this->isCsrfTokenValid('delete'.$ejercicio->getId(), $request->getPayload()->getString('_token'))) {
            return $this->redirectToRoute('app_ejercicio_psicotecnico_index');
        }

        $entityManager->remove($ejercicio);
        $entityManager->flush();
        $this->addFlash('success', 'Ejercicio eliminado.');

        return $this->redirectToRoute('app_ejercicio_psicotecnico_index');
    }

    #[Route('/pdf', name: 'app_ejercicio_psicotecnico_pdf', methods: ['GET', 'POST'])]
    public function pdf(
        Request $request,
        DificultadPsicotecnicoRepository $dificultades,
        ExtractorPdfPsicotecnico $extractor,
        BloqueEjerciciosPsicotecnico $parser,
        KernelInterface $kernel,
    ): Response {
        $activas = $dificultades->findActivas();
        if ($request->isMethod('POST')) {
            set_time_limit(120);
            if (!$this->isCsrfTokenValid('ejercicios_psico_pdf', $request->getPayload()->getString('_token'))) {
                $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

                return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
            }

            $dificultad = $dificultades->find(EnteroDePeticion::opcional($request->getPayload(), 'dificultad'));
            $subido = $request->files->get('pdf');
            if (!$dificultad instanceof DificultadPsicotecnico || !$dificultad->isActivo()) {
                $this->addFlash('error', 'Elige un nivel de dificultad activo.');

                return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
            }
            if (!$subido instanceof UploadedFile || !$subido->isValid()) {
                $this->addFlash('error', 'Sube el PDF del simulacro.');

                return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
            }
            if (strtolower($subido->getClientOriginalExtension()) !== 'pdf') {
                $this->addFlash('error', 'El archivo tiene que ser un PDF.');

                return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
            }
            if ($subido->getSize() > 40 * 1024 * 1024) {
                $this->addFlash('error', 'El PDF es demasiado grande. El máximo es 40 MB.');

                return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
            }

            $lote = bin2hex(random_bytes(8));
            $carpeta = $kernel->getProjectDir().'/public/psicotecnico_figuras/'.$lote;
            $guardado = $subido->move($carpeta, 'origen.pdf');
            $lectura = $extractor->extraer($guardado->getPathname(), $carpeta, '/psicotecnico_figuras/'.$lote);
            $lectura['ejercicios'] = array_values(array_filter(
                $lectura['ejercicios'],
                static fn (array $fila): bool => ($fila['tipo'] ?? '') !== 'memoria',
            ));
            if ($lectura['ejercicios'] === []) {
                $this->addFlash('error', $lectura['errores'][0] ?? 'No se han podido leer ejercicios en ese PDF.');

                return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
            }
            if (($lectura['memoria_omitida'] ?? 0) > 0) {
                $this->addFlash('info', 'Las preguntas de memoria visual no entran en el test. Esas se suben como PDF en Archivos.');
            }

            $bloque = $extractor->bloque($lectura['ejercicios']);
            $comprobacion = $parser->parsear($bloque);
            $request->getSession()->set(self::SESION_LOTE, [
                'dificultad_id' => $dificultad->getId(),
                'bloque' => $bloque,
            ]);
            if ($comprobacion['errores'] !== []) {
                $this->addFlash('error', 'Se han leído los ejercicios, pero hay alguno por revisar antes de publicarlos.');
            } elseif ($lectura['errores'] !== []) {
                $this->addFlash('info', $lectura['errores'][0]);
            }

            return $this->redirectToRoute('app_ejercicio_psicotecnico_previsualizar');
        }

        $guardado = $this->lote($request->getSession());

        return $this->render('psicotecnico/ejercicio_pdf.html.twig', [
            'dificultades' => $activas,
            'dificultadId' => is_array($guardado) ? (int) ($guardado['dificultad_id'] ?? 0) : 0,
        ]);
    }

    #[Route('/previsualizar', name: 'app_ejercicio_psicotecnico_previsualizar', methods: ['GET'])]
    public function previsualizar(
        Request $request,
        DificultadPsicotecnicoRepository $dificultades,
        TiposEjercicioPsicotecnico $tipos,
        BloqueEjerciciosPsicotecnico $parser,
    ): Response {
        $guardado = $this->lote($request->getSession());
        if ($guardado === null || trim((string) ($guardado['bloque'] ?? '')) === '') {
            $this->addFlash('error', 'No hay un lote para previsualizar. Sube el PDF de nuevo.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
        }

        $dificultad = $dificultades->find((int) ($guardado['dificultad_id'] ?? 0));
        if (!$dificultad instanceof DificultadPsicotecnico || !$dificultad->isActivo()) {
            $this->addFlash('error', 'El nivel de dificultad de este lote ya no está activo.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
        }

        $resultado = $this->sinMemoria((string) $guardado['bloque'], $parser);
        $resumen = [];
        foreach ($resultado['ejercicios'] as $ejercicio) {
            $resumen[$ejercicio['tipo']] = ($resumen[$ejercicio['tipo']] ?? 0) + 1;
        }

        return $this->render('psicotecnico/ejercicio_preview.html.twig', [
            'ejercicios' => $resultado['ejercicios'],
            'errores' => $resultado['errores'],
            'bloque' => $resultado['bloque'],
            'dificultad' => $dificultad,
            'tipos' => array_diff_key($tipos->todos(), ['memoria' => true]),
            'resumen' => $resumen,
            'puedePublicar' => $resultado['errores'] === [] && $resultado['ejercicios'] !== [],
        ]);
    }

    #[Route('/publicar', name: 'app_ejercicio_psicotecnico_publicar', methods: ['POST'])]
    public function publicar(
        Request $request,
        DificultadPsicotecnicoRepository $dificultades,
        BloqueEjerciciosPsicotecnico $parser,
        EntityManagerInterface $entityManager,
    ): Response {
        $session = $request->getSession();
        $guardado = $this->lote($session);
        if ($guardado === null) {
            $this->addFlash('error', 'No hay un lote para publicar. Sube el PDF de nuevo.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
        }
        if (!$this->isCsrfTokenValid('ejercicios_psico_publicar', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_previsualizar');
        }

        $bloque = trim($request->getPayload()->getString('bloque'));
        if ($bloque === '') {
            $bloque = (string) ($guardado['bloque'] ?? '');
        }

        $dificultad = $dificultades->find(EnteroDePeticion::opcional($request->getPayload(), 'dificultad', (int) ($guardado['dificultad_id'] ?? 0)));
        $session->set(self::SESION_LOTE, [
            'dificultad_id' => $dificultad instanceof DificultadPsicotecnico ? $dificultad->getId() : ($guardado['dificultad_id'] ?? 0),
            'bloque' => $bloque,
        ]);

        if (!$dificultad instanceof DificultadPsicotecnico || !$dificultad->isActivo()) {
            $this->addFlash('error', 'El nivel de dificultad ya no está activo.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_pdf');
        }

        $resultado = $this->sinMemoria($bloque, $parser);
        if ($resultado['errores'] !== [] || $resultado['ejercicios'] === []) {
            $this->addFlash('error', 'Todavía hay ejercicios por corregir. No se ha publicado ninguno.');

            return $this->redirectToRoute('app_ejercicio_psicotecnico_previsualizar');
        }

        foreach ($resultado['ejercicios'] as $fila) {
            $ejercicio = new EjercicioPsicotecnico();
            $ejercicio->setTipo($fila['tipo']);
            $ejercicio->setDificultad($dificultad);
            $ejercicio->setEnunciado($fila['enunciado']);
            $ejercicio->setFigura($fila['figura'] !== '' ? $fila['figura'] : null);
            $ejercicio->setOpcionA($fila['opcionA']);
            $ejercicio->setOpcionB($fila['opcionB']);
            $ejercicio->setOpcionC($fila['opcionC']);
            $ejercicio->setOpcionD($fila['opcionD']);
            $ejercicio->setRespuestaCorrecta($fila['respuestaCorrecta']);
            $ejercicio->setSolucion($fila['solucion']);
            $ejercicio->setActivo(true);
            $entityManager->persist($ejercicio);
        }
        $entityManager->flush();
        $session->remove(self::SESION_LOTE);

        $total = count($resultado['ejercicios']);
        $this->addFlash('success', 'Publicados '.$total.' ejercicio'.($total === 1 ? '' : 's').'. Ya entran en los tests de '.$dificultad->getNombre().'.');

        return $this->redirectToRoute('app_ejercicio_psicotecnico_index');
    }

    /**
     * @return array{ejercicios: list<array<string, mixed>>, errores: list<string>, bloque: string}
     */
    private function sinMemoria(string $bloque, BloqueEjerciciosPsicotecnico $parser): array
    {
        $bloque = str_replace(["\r\n", "\r"], "\n", $bloque);
        $trozos = preg_split('/^\s*---\s*$/m', $bloque) ?: [];
        $quedan = [];
        foreach ($trozos as $trozo) {
            $trozo = trim($trozo);
            if ($trozo === '' || preg_match('/^TIPO:\s*memoria\b/mi', $trozo)) {
                continue;
            }
            $quedan[] = $trozo;
        }
        $bloque = implode("\n---\n", $quedan);
        $resultado = $parser->parsear($bloque);
        $resultado['bloque'] = $bloque;

        return $resultado;
    }

    /**
     * @return array{dificultad_id?: int|string, bloque?: string}|null
     */
    private function lote(SessionInterface $session): ?array
    {
        $datos = $session->get(self::SESION_LOTE);

        return is_array($datos) ? $datos : null;
    }
}
