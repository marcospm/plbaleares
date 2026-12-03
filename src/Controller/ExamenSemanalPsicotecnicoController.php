<?php

namespace App\Controller;

use App\Entity\DificultadPsicotecnico;
use App\Entity\EjercicioPsicotecnico;
use App\Entity\ExamenSemanal;
use App\Entity\User;
use App\Repository\DificultadPsicotecnicoRepository;
use App\Repository\EjercicioPsicotecnicoRepository;
use App\Repository\GrupoRepository;
use App\Repository\UserRepository;
use App\Service\BloqueEjerciciosPsicotecnico;
use App\Service\ExamenSemanalDesdePegado;
use App\Service\ExtractorPdfPsicotecnico;
use App\Service\SeleccionEjerciciosPsicotecnico;
use App\Service\TiposEjercicioPsicotecnico;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/examen-semanal/psicotecnico', priority: 10)]
#[IsGranted('ROLE_PROFESOR')]
class ExamenSemanalPsicotecnicoController extends AbstractController
{
    private const SESION = 'examen_semanal_psico';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ExamenSemanalDesdePegado $examenes,
        private EjercicioPsicotecnicoRepository $ejercicios,
        private DificultadPsicotecnicoRepository $dificultades,
        private GrupoRepository $grupos,
        private UserRepository $usuarios,
        private TiposEjercicioPsicotecnico $tipos,
        private SeleccionEjerciciosPsicotecnico $seleccion,
        private BloqueEjerciciosPsicotecnico $parser,
        private ExtractorPdfPsicotecnico $extractor,
        private KernelInterface $kernel,
    ) {
    }

    #[Route('/banco', name: 'app_examen_semanal_psico_banco', methods: ['GET', 'POST'])]
    public function banco(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            return $this->previsualizarBanco($request);
        }

        return $this->render('examen_semanal/psico_banco.html.twig', [
            'dificultades' => $this->dificultades->findActivas(),
            'tipos' => $this->tipos->todos(),
            'grupos' => $this->grupos->findBy([], ['nombre' => 'ASC']),
            'alumnos' => $this->usuarios->findAlumnosActivos(),
            'datos' => [],
            'seleccionados' => array_keys($this->tipos->todos()),
            'numero' => 20,
        ]);
    }

    #[Route('/pdf', name: 'app_examen_semanal_psico_pdf', methods: ['GET', 'POST'])]
    public function pdf(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            return $this->previsualizarPdf($request);
        }

        $guardado = $request->getSession()->get(self::SESION);
        $datos = [];
        $bloque = '';
        if (is_array($guardado) && ($guardado['origen'] ?? '') === 'pdf') {
            $datos = is_array($guardado['datos'] ?? null) ? $guardado['datos'] : [];
            $bloque = trim((string) ($guardado['bloque'] ?? ''));
        }

        return $this->render('examen_semanal/psico_pdf.html.twig', $this->datosFormulario(
            $datos,
            $bloque === '' && (int) ($datos['borradorId'] ?? 0) === 0
        ));
    }

    #[Route('/previsualizar', name: 'app_examen_semanal_psico_preview', methods: ['GET'])]
    public function previsualizar(Request $request): Response
    {
        $guardado = $request->getSession()->get(self::SESION);
        if (!is_array($guardado)) {
            $this->addFlash('error', 'No hay una previsualización abierta. Vuelve a empezar.');

            return $this->redirectToRoute('app_examen_semanal_new');
        }

        return $this->render('examen_semanal/psico_preview.html.twig', $this->datosPreview($guardado));
    }

    #[Route('/{id}/continuar', name: 'app_examen_semanal_psico_continuar', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function continuar(ExamenSemanal $examen, Request $request): Response
    {
        if (!$examen->isBorrador() || !$examen->isPsicotecnico()) {
            $this->addFlash('error', 'Ese borrador ya no está disponible.');

            return $this->redirectToRoute('app_examen_semanal_index');
        }

        $meta = $examen->getBorradorMeta() ?? [];
        $datos = $this->examenes->datosDesdeExamen($examen);
        $datos['dificultadId'] = (int) ($meta['dificultadId'] ?? $examen->getDificultadPsicotecnico()?->getId() ?? 0);
        if (($meta['origen'] ?? '') === 'banco') {
            $request->getSession()->set(self::SESION, [
                'origen' => 'banco',
                'datos' => $datos,
                'ids' => $examen->getEjerciciosIds(),
                'borradorId' => $examen->getId(),
            ]);

            return $this->redirectToRoute('app_examen_semanal_psico_preview');
        }

        $bloque = trim((string) $examen->getBloqueBorrador());
        if ($bloque === '' || $bloque === 'banco') {
            $this->addFlash('error', 'Ese borrador no tiene el PDF leído. Súbelo otra vez.');
            $request->getSession()->set(self::SESION, [
                'origen' => 'pdf',
                'datos' => $datos,
                'bloque' => '',
            ]);

            return $this->redirectToRoute('app_examen_semanal_psico_pdf');
        }

        $request->getSession()->set(self::SESION, [
            'origen' => 'pdf',
            'datos' => $datos,
            'bloque' => $bloque,
        ]);

        return $this->redirectToRoute('app_examen_semanal_psico_preview');
    }

    #[Route('/guardar', name: 'app_examen_semanal_psico_guardar', methods: ['POST'])]
    public function guardar(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('examen_semanal_psico', $request->request->getString('_token'))) {
            $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

            return $this->redirectToRoute('app_examen_semanal_index');
        }

        $guardado = $request->getSession()->get(self::SESION);
        if (!is_array($guardado)) {
            $this->addFlash('error', 'No hay una previsualización abierta. Vuelve a empezar.');

            return $this->redirectToRoute('app_examen_semanal_new');
        }

        $usuario = $this->getUser();
        if (!$usuario instanceof User) {
            throw $this->createAccessDeniedException();
        }

        $accion = $request->request->getString('accion');
        $origen = (string) ($guardado['origen'] ?? '');
        $datos = is_array($guardado['datos'] ?? null) ? $guardado['datos'] : [];
        $datos['tipo'] = 'psicotecnico';
        $datos['dificultad'] = 'indeterminado';
        if ($origen !== 'banco') {
            $bloque = trim($request->request->getString('bloque'));
            if ($bloque === '') {
                $bloque = (string) ($guardado['bloque'] ?? '');
            }
            $resultado = $this->leerBloque($bloque);
            $guardado['origen'] = 'pdf';
            $guardado['bloque'] = $resultado['bloque'];
            $guardado['ejercicios'] = $resultado['ejercicios'];
            $guardado['errores'] = $resultado['errores'];
            $request->getSession()->set(self::SESION, $guardado);
            if ($accion === 'publicar' && ($resultado['errores'] !== [] || $resultado['ejercicios'] === [])) {
                $this->addFlash('error', 'Todavía hay ejercicios por corregir. No se ha publicado el examen. Puedes guardarlo como borrador.');

                return $this->redirectToRoute('app_examen_semanal_psico_preview');
            }
        }
        $dificultad = $this->dificultades->find((int) ($datos['dificultadId'] ?? 0));
        if (!$dificultad instanceof DificultadPsicotecnico) {
            $this->addFlash('error', 'El nivel de dificultad ya no está disponible.');

            return $this->redirectToRoute('app_examen_semanal_index');
        }

        try {
            if ($accion === 'borrador') {
                $examen = $this->dejarBorrador($usuario, $datos, $guardado, $dificultad);
                $this->addFlash('success', sprintf(
                    'Borrador «%s» guardado. Los alumnos no lo ven y esos ejercicios no entran en los tests hasta que lo publiques.',
                    $examen->getNombre()
                ));
            } elseif ($accion === 'publicar') {
                $examen = $this->publicar($usuario, $datos, $guardado, $dificultad);
                $this->examenes->notificar($examen);
                $this->examenes->invalidarCache();
                $this->addFlash('success', sprintf(
                    'Examen «%s» publicado con %d ejercicios. Solo se pueden hacer dentro de este examen.',
                    $examen->getNombre(),
                    $examen->getNumeroPreguntas()
                ));
            } else {
                $this->addFlash('error', 'No se reconoció la acción.');

                return $this->redirectToRoute('app_examen_semanal_index');
            }
        } catch (\RuntimeException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute($origen === 'banco' ? 'app_examen_semanal_psico_banco' : 'app_examen_semanal_psico_preview');
        }

        $request->getSession()->remove(self::SESION);

        return $this->redirectToRoute('app_examen_semanal_index');
    }

    private function previsualizarBanco(Request $request): Response
    {
        $entrada = $this->entrada($request);
        $validacion = $this->examenes->validar('psicotecnico', $entrada);
        $dificultad = $this->dificultades->find($request->request->getInt('dificultadId'));
        $tipos = $this->tiposElegidos($request->request->all('tipos'));
        $numero = $request->request->getInt('numero');
        $error = $validacion['error'];
        if (!$dificultad instanceof DificultadPsicotecnico || !$dificultad->isActivo()) {
            $error = 'Elige un nivel de dificultad activo.';
        } elseif ($tipos === []) {
            $error = 'Elige al menos un tipo de ejercicio.';
        } elseif ($numero < 1) {
            $error = 'Indica cuántos ejercicios quieres.';
        }

        $datos = $validacion['datos'];
        $datos['dificultadId'] = $dificultad?->getId() ?? 0;
        $datos['borradorId'] = $request->request->getInt('borrador_id');
        if ($error !== null) {
            $this->addFlash('error', $error);

            return $this->render('examen_semanal/psico_banco.html.twig', [
                'dificultades' => $this->dificultades->findActivas(),
                'tipos' => $this->tipos->todos(),
                'grupos' => $this->grupos->findBy([], ['nombre' => 'ASC']),
            'alumnos' => $this->usuarios->findAlumnosActivos(),
                'datos' => $datos,
                'seleccionados' => $tipos,
                'numero' => $numero > 0 ? $numero : 20,
            ]);
        }

        $bolsas = $this->ejercicios->idsActivosPorTipo($tipos, (int) $dificultad->getId());
        $ocupados = $this->idsOcupados($datos['borradorId']);
        foreach ($bolsas as $tipo => $ids) {
            $bolsas[$tipo] = array_values(array_filter($ids, static fn (int $id): bool => !isset($ocupados[$id])));
        }
        try {
            $ids = $this->seleccion->repartir($bolsas, $numero);
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage().' Solo se ofrecen ejercicios que nadie ha hecho y que no están en otro examen semanal.');

            return $this->render('examen_semanal/psico_banco.html.twig', [
                'dificultades' => $this->dificultades->findActivas(),
                'tipos' => $this->tipos->todos(),
                'grupos' => $this->grupos->findBy([], ['nombre' => 'ASC']),
            'alumnos' => $this->usuarios->findAlumnosActivos(),
                'datos' => $datos,
                'seleccionados' => $tipos,
                'numero' => $numero,
            ]);
        }

        $request->getSession()->set(self::SESION, [
            'origen' => 'banco',
            'datos' => $datos,
            'ids' => $ids,
        ]);

        return $this->redirectToRoute('app_examen_semanal_psico_preview');
    }

    private function previsualizarPdf(Request $request): Response
    {
        set_time_limit(180);
        if (!$this->isCsrfTokenValid('examen_semanal_psico_pdf', $request->request->getString('_token'))) {
            $this->addFlash('error', 'La sesión del formulario ha caducado. Vuelve a intentarlo.');

            return $this->redirectToRoute('app_examen_semanal_psico_pdf');
        }

        $entrada = $this->entrada($request);
        $validacion = $this->examenes->validar('psicotecnico', $entrada);
        $dificultad = $this->dificultades->find($request->request->getInt('dificultadId'));
        $datos = $validacion['datos'];
        $datos['dificultadId'] = $dificultad?->getId() ?? 0;
        $datos['borradorId'] = $request->request->getInt('borrador_id');
        $error = $validacion['error'];
        if (!$dificultad instanceof DificultadPsicotecnico || !$dificultad->isActivo()) {
            $error = 'Elige un nivel de dificultad activo.';
        }

        $guardado = $request->getSession()->get(self::SESION);
        $bloquePrevio = '';
        if (is_array($guardado) && ($guardado['origen'] ?? '') === 'pdf') {
            $bloquePrevio = trim((string) ($guardado['bloque'] ?? ''));
        }
        if ($bloquePrevio === '' && (int) $datos['borradorId'] > 0) {
            $examen = $this->entityManager->find(ExamenSemanal::class, (int) $datos['borradorId']);
            if ($examen instanceof ExamenSemanal && $examen->isBorrador() && $examen->isPsicotecnico()) {
                $bloqueGuardado = trim((string) $examen->getBloqueBorrador());
                $bloquePrevio = $bloqueGuardado === 'banco' ? '' : $bloqueGuardado;
            }
        }

        if ($error !== null) {
            $this->addFlash('error', $error);

            return $this->render('examen_semanal/psico_pdf.html.twig', $this->datosFormulario($datos, $bloquePrevio === ''));
        }

        $subido = $request->files->get('pdf');
        $hayArchivo = $subido instanceof UploadedFile && $subido->getClientOriginalName() !== '';
        if ($hayArchivo) {
            $leido = $this->leerPdf($subido);
            if ($leido['error'] !== null) {
                $this->addFlash('error', $leido['error']);

                return $this->render('examen_semanal/psico_pdf.html.twig', $this->datosFormulario($datos, $bloquePrevio === ''));
            }
            if ($leido['memoriaOmitida'] > 0) {
                $this->addFlash('info', 'Las preguntas de memoria visual no entran en el examen. Esas se suben como PDF en Archivos.');
            }
            if ($leido['avisos'] !== []) {
                $this->addFlash('info', $leido['avisos'][0]);
            }
            $bloquePrevio = $leido['bloque'];
        } elseif ($bloquePrevio === '') {
            $this->addFlash('error', 'Sube el PDF del simulacro.');

            return $this->render('examen_semanal/psico_pdf.html.twig', $this->datosFormulario($datos, true));
        }

        $resultado = $this->leerBloque($bloquePrevio);
        if ($resultado['ejercicios'] === [] && $resultado['errores'] !== []) {
            $this->addFlash('error', $resultado['errores'][0]);

            return $this->render('examen_semanal/psico_pdf.html.twig', $this->datosFormulario($datos, true));
        }

        $request->getSession()->set(self::SESION, [
            'origen' => 'pdf',
            'datos' => $datos,
            'bloque' => $resultado['bloque'],
            'ejercicios' => $resultado['ejercicios'],
            'errores' => $resultado['errores'],
        ]);

        return $this->redirectToRoute('app_examen_semanal_psico_preview');
    }

    /**
     * @param array<string, mixed> $datos
     * @param array<string, mixed> $guardado
     */
    private function dejarBorrador(User $usuario, array $datos, array $guardado, DificultadPsicotecnico $dificultad): ExamenSemanal
    {
        $origen = (string) $guardado['origen'];
        $bloque = $origen === 'banco' ? 'banco' : (string) ($guardado['bloque'] ?? '');
        $ids = $origen === 'banco' ? array_map('intval', is_array($guardado['ids'] ?? null) ? $guardado['ids'] : []) : [];
        $validas = $origen === 'banco' ? count($ids) : count(is_array($guardado['ejercicios'] ?? null) ? $guardado['ejercicios'] : []);
        $examen = $this->examenes->guardarBorrador($usuario, $datos, $bloque, [
            'tipo' => 'psicotecnico',
            'origen' => $origen,
            'dificultadId' => $dificultad->getId(),
        ], $validas);
        $examen->setPsicotecnico(true);
        $examen->setDificultadPsicotecnico($dificultad);
        $examen->setEjerciciosIds($ids);
        if ($origen === 'banco') {
            $this->apartar($ids);
        }
        $this->entityManager->flush();

        return $examen;
    }

    /**
     * @param array<string, mixed> $datos
     * @param array<string, mixed> $guardado
     */
    private function publicar(User $usuario, array $datos, array $guardado, DificultadPsicotecnico $dificultad): ExamenSemanal
    {
        $origen = (string) $guardado['origen'];
        $examen = null;
        if ($origen !== 'banco' && ($guardado['errores'] ?? []) !== []) {
            throw new \RuntimeException('Corrige los ejercicios marcados antes de publicar. Puedes guardarlo como borrador.');
        }

        $conexion = $this->entityManager->getConnection();
        $conexion->beginTransaction();
        try {
            $ids = $origen === 'banco'
                ? array_map('intval', is_array($guardado['ids'] ?? null) ? $guardado['ids'] : [])
                : $this->crearEjercicios(is_array($guardado['ejercicios'] ?? null) ? $guardado['ejercicios'] : [], $dificultad);
            if ($ids === []) {
                throw new \RuntimeException('No hay ejercicios para publicar.');
            }
            if ($origen === 'banco') {
                $this->apartar($ids);
            }

            $examen = $this->examenes->tomarBorrador($datos) ?? new ExamenSemanal();
            $this->rellenarPublicado($examen, $usuario, $datos, $dificultad, $ids, $origen);
            $conexion->commit();
        } catch (\Throwable $e) {
            if ($conexion->isTransactionActive()) {
                $conexion->rollBack();
            }
            $this->entityManager->clear();
            if ($e instanceof \RuntimeException) {
                throw $e;
            }

            throw new \RuntimeException('No se pudo publicar el examen.', 0, $e);
        }

        if (!$examen instanceof ExamenSemanal) {
            throw new \RuntimeException('No se pudo publicar el examen.');
        }

        return $examen;
    }

    /**
     * @param list<array<string, mixed>> $filas
     * @return list<int>
     */
    private function crearEjercicios(array $filas, DificultadPsicotecnico $dificultad): array
    {
        $ids = [];
        foreach ($filas as $fila) {
            $ejercicio = new EjercicioPsicotecnico();
            $ejercicio->setTipo((string) $fila['tipo']);
            $ejercicio->setDificultad($dificultad);
            $ejercicio->setEnunciado((string) $fila['enunciado']);
            $figura = trim((string) ($fila['figura'] ?? ''));
            $ejercicio->setFigura($figura !== '' ? $figura : null);
            $ejercicio->setOpcionA((string) $fila['opcionA']);
            $ejercicio->setOpcionB((string) $fila['opcionB']);
            $ejercicio->setOpcionC((string) $fila['opcionC']);
            $ejercicio->setOpcionD((string) $fila['opcionD']);
            $ejercicio->setRespuestaCorrecta((string) $fila['respuestaCorrecta']);
            $ejercicio->setSolucion((string) $fila['solucion']);
            $ejercicio->setActivo(false);
            $this->entityManager->persist($ejercicio);
            $this->entityManager->flush();
            $id = $ejercicio->getId();
            if ($id === null) {
                throw new \RuntimeException('No se pudo guardar un ejercicio.');
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param list<int> $ids
     */
    private function rellenarPublicado(ExamenSemanal $examen, User $usuario, array $datos, DificultadPsicotecnico $dificultad, array $ids, string $origen): void
    {
        $apertura = new \DateTime((string) $datos['fechaAperturaIso']);
        $cierre = new \DateTime((string) $datos['fechaCierreIso']);
        $examen->setNombre((string) $datos['nombre']);
        $descripcion = trim((string) ($datos['descripcion'] ?? ''));
        $examen->setDescripcion($descripcion !== '' ? $descripcion : null);
        $examen->setFechaApertura($apertura);
        $examen->setFechaCierre($cierre);
        $examen->setDificultad('indeterminado');
        if ($examen->getCreadoPor() === null) {
            $examen->setCreadoPor($usuario);
        }
        $this->examenes->asignarAudiencia($examen, $datos);
        $examen->setMunicipio(null);
        $examen->setConvocatoria(null);
        $examen->setModoCreacion('preguntas_especificas');
        $examen->setActivo(true);
        $examen->setBorrador(false);
        $examen->setBloqueBorrador(null);
        $examen->setBorradorMeta([
            'tipo' => 'psicotecnico',
            'origen' => $origen === 'banco' ? 'banco' : 'pdf',
            'dificultadId' => $dificultad->getId(),
        ]);
        $examen->setPsicotecnico(true);
        $examen->setDificultadPsicotecnico($dificultad);
        $examen->setEjerciciosIds($ids);
        $examen->setNumeroPreguntas(count($ids));
        $this->entityManager->persist($examen);
        $this->entityManager->flush();
    }

    /**
     * @param list<int> $ids
     */
    private function apartar(array $ids): void
    {
        foreach ($this->ejercicios->findByIds($ids) as $ejercicio) {
            $ejercicio->setActivo(false);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function entrada(Request $request): array
    {
        return [
            'nombre' => $request->request->getString('nombre'),
            'descripcion' => $request->request->getString('descripcion'),
            'fechaApertura' => $request->request->getString('fechaApertura'),
            'fechaCierre' => $request->request->getString('fechaCierre'),
            'grupoId' => $request->request->getInt('grupo'),
            'alumnoId' => $request->request->getInt('alumno'),
            'dificultad' => 'indeterminado',
        ];
    }

    /**
     * @param array<string, mixed> $datos
     * @return array<string, mixed>
     */
    private function datosFormulario(array $datos, bool $pdfObligatorio): array
    {
        return [
            'dificultades' => $this->dificultades->findActivas(),
            'grupos' => $this->grupos->findBy([], ['nombre' => 'ASC']),
            'alumnos' => $this->usuarios->findAlumnosActivos(),
            'datos' => $datos,
            'pdfObligatorio' => $pdfObligatorio,
        ];
    }

    /**
     * @param array<string, mixed> $guardado
     * @return array<string, mixed>
     */
    private function datosPreview(array $guardado): array
    {
        $origen = (string) ($guardado['origen'] ?? '');
        $datos = is_array($guardado['datos'] ?? null) ? $guardado['datos'] : [];
        if ($origen === 'banco') {
            $ids = array_map('intval', is_array($guardado['ids'] ?? null) ? $guardado['ids'] : []);

            return [
                'origen' => 'banco',
                'datos' => $datos,
                'ejercicios' => $this->filasDeIds($ids),
                'errores' => [],
                'puedePublicar' => $ids !== [],
                'tipos' => $this->tipos->todos(),
                'bloque' => '',
                'resumen' => [],
            ];
        }

        $resultado = $this->leerBloque((string) ($guardado['bloque'] ?? ''));
        $resumen = [];
        foreach ($resultado['ejercicios'] as $ejercicio) {
            $tipo = (string) ($ejercicio['tipo'] ?? '');
            if ($tipo !== '') {
                $resumen[$tipo] = ($resumen[$tipo] ?? 0) + 1;
            }
        }

        return [
            'origen' => 'pdf',
            'datos' => $datos,
            'ejercicios' => $resultado['ejercicios'],
            'errores' => $resultado['errores'],
            'puedePublicar' => $resultado['errores'] === [] && $resultado['ejercicios'] !== [],
            'tipos' => array_diff_key($this->tipos->todos(), ['memoria' => true]),
            'bloque' => $resultado['bloque'],
            'resumen' => $resumen,
        ];
    }

    /**
     * @return array{bloque: string, error: ?string, memoriaOmitida: int, avisos: list<string>}
     */
    private function leerPdf(UploadedFile $subido): array
    {
        $vacio = ['bloque' => '', 'error' => null, 'memoriaOmitida' => 0, 'avisos' => []];
        if (!$subido->isValid()) {
            $vacio['error'] = 'No se ha podido subir el PDF.';

            return $vacio;
        }
        if (strtolower($subido->getClientOriginalExtension()) !== 'pdf') {
            $vacio['error'] = 'El archivo tiene que ser un PDF.';

            return $vacio;
        }
        if ($subido->getSize() > 40 * 1024 * 1024) {
            $vacio['error'] = 'El PDF es demasiado grande. El máximo es 40 MB.';

            return $vacio;
        }

        $lote = bin2hex(random_bytes(8));
        $carpeta = $this->kernel->getProjectDir().'/public/psicotecnico_figuras/'.$lote;
        $guardado = $subido->move($carpeta, 'origen.pdf');
        $lectura = $this->extractor->extraer($guardado->getPathname(), $carpeta, '/psicotecnico_figuras/'.$lote);
        $ejercicios = array_values(array_filter(
            $lectura['ejercicios'],
            static fn (array $fila): bool => ($fila['tipo'] ?? '') !== 'memoria',
        ));
        if ($ejercicios === []) {
            $vacio['error'] = $lectura['errores'][0] ?? 'No se han podido leer ejercicios en ese PDF.';

            return $vacio;
        }

        return [
            'bloque' => $this->extractor->bloque($ejercicios),
            'error' => null,
            'memoriaOmitida' => (int) ($lectura['memoria_omitida'] ?? 0),
            'avisos' => $lectura['errores'],
        ];
    }

    /**
     * @return array{ejercicios: list<array<string, mixed>>, errores: list<string>, bloque: string}
     */
    private function leerBloque(string $bloque): array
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
        $resultado = $this->parser->parsear($bloque);
        $resultado['bloque'] = $bloque;

        return $resultado;
    }

    /**
     * @param mixed $recibidos
     * @return list<string>
     */
    private function tiposElegidos(mixed $recibidos): array
    {
        if (!is_array($recibidos)) {
            return [];
        }
        $elegidos = [];
        foreach ($recibidos as $tipo) {
            if (is_string($tipo) && $this->tipos->es($tipo)) {
                $elegidos[] = $tipo;
            }
        }

        return array_values(array_unique($elegidos));
    }

    /**
     * @return array<int, true>
     */
    private function idsOcupados(int $borradorPropio): array
    {
        $conexion = $this->entityManager->getConnection();
        $ocupados = [];
        foreach (['SELECT preguntas_ids FROM examen_psicotecnico', "SELECT preguntas_ids FROM examen_borrador WHERE tipo_examen = 'psicotecnico'"] as $sql) {
            foreach ($conexion->fetchFirstColumn($sql) as $json) {
                $this->marcarIds($ocupados, $json);
            }
        }
        $filas = $conexion->fetchAllAssociative('SELECT id, ejercicios_ids FROM examen_semanal WHERE psicotecnico = 1 AND ejercicios_ids IS NOT NULL');
        foreach ($filas as $fila) {
            if ((int) $fila['id'] === $borradorPropio) {
                continue;
            }
            $this->marcarIds($ocupados, $fila['ejercicios_ids']);
        }

        return $ocupados;
    }

    /**
     * @param array<int, true> $ocupados
     */
    private function marcarIds(array &$ocupados, mixed $json): void
    {
        $ids = is_string($json) ? json_decode($json, true) : $json;
        if (!is_array($ids)) {
            return;
        }
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ocupados[$id] = true;
            }
        }
    }

    /**
     * @param list<int> $ids
     * @return list<array{numero: int, tipo: string, enunciado: string, figura: string, opcionA: string, opcionB: string, opcionC: string, opcionD: string, respuestaCorrecta: string}>
     */
    private function filasDeIds(array $ids): array
    {
        $mapa = [];
        foreach ($this->ejercicios->findByIds($ids) as $ejercicio) {
            $id = $ejercicio->getId();
            if ($id !== null) {
                $mapa[$id] = $ejercicio;
            }
        }
        $filas = [];
        $numero = 0;
        foreach ($ids as $id) {
            $ejercicio = $mapa[$id] ?? null;
            if (!$ejercicio instanceof EjercicioPsicotecnico) {
                continue;
            }
            ++$numero;
            $filas[] = [
                'numero' => $numero,
                'tipo' => (string) $ejercicio->getTipo(),
                'enunciado' => (string) $ejercicio->getEnunciado(),
                'figura' => (string) ($ejercicio->getFigura() ?? ''),
                'opcionA' => (string) $ejercicio->getOpcionA(),
                'opcionB' => (string) $ejercicio->getOpcionB(),
                'opcionC' => (string) $ejercicio->getOpcionC(),
                'opcionD' => (string) $ejercicio->getOpcionD(),
                'respuestaCorrecta' => (string) $ejercicio->getRespuestaCorrecta(),
            ];
        }

        return $filas;
    }
}
