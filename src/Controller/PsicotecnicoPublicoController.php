<?php

namespace App\Controller;

use App\Entity\AperturaArchivoPsicotecnico;
use App\Http\EnteroDePeticion;
use App\Entity\ArchivoPsicotecnico;
use App\Entity\RealizacionArchivoPsicotecnico;
use App\Entity\User;
use App\Repository\ArchivoPsicotecnicoRepository;
use App\Repository\CategoriaPsicotecnicoRepository;
use App\Repository\DificultadPsicotecnicoRepository;
use App\Repository\RealizacionArchivoPsicotecnicoRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

#[Route('/psicotecnicos')]
class PsicotecnicoPublicoController extends AbstractController
{
    #[Route('/', name: 'app_psicotecnico_publico_index', methods: ['GET'])]
    public function index(
        Request $request,
        ArchivoPsicotecnicoRepository $archivoRepository,
        CategoriaPsicotecnicoRepository $categoriaRepository,
        DificultadPsicotecnicoRepository $dificultadRepository,
        RealizacionArchivoPsicotecnicoRepository $realizacionRepository,
    ): Response {
        $search = trim((string) $request->query->get('search', ''));
        $categoriaId = EnteroDePeticion::opcional($request->query, 'categoria');
        $categoriaId = $categoriaId > 0 ? $categoriaId : null;
        $dificultadId = EnteroDePeticion::opcional($request->query, 'dificultad');
        $dificultadId = $dificultadId > 0 ? $dificultadId : null;
        $estado = $request->query->getString('estado');
        if (!in_array($estado, ['pendiente', 'realizado'], true)) {
            $estado = '';
        }

        $grupos = $archivoRepository->findGruposVisibles($categoriaId, $search !== '' ? $search : null, $dificultadId);
        $esAlumno = $this->esAlumno();
        $hechas = 0;
        $pendientes = 0;
        if ($esAlumno) {
            $usuario = $this->getUser();
            $realizados = $usuario instanceof User && $usuario->getId() !== null
                ? $realizacionRepository->idsPorUsuario($usuario->getId())
                : [];
            foreach ($grupos as $indice => $grupo) {
                $grupos[$indice]['realizado'] = $this->grupoRealizado($grupo['archivos'], $realizados);
                if ($grupos[$indice]['realizado']) {
                    ++$hechas;
                } else {
                    ++$pendientes;
                }
            }
            if ($estado !== '') {
                $esperado = $estado === 'realizado';
                $grupos = array_values(array_filter(
                    $grupos,
                    static fn (array $grupo): bool => $grupo['realizado'] === $esperado
                ));
            }
        } else {
            $estado = '';
        }

        return $this->render('psicotecnico/publico_index.html.twig', [
            'grupos' => $grupos,
            'categorias' => $categoriaRepository->findActivas(),
            'dificultades' => $dificultadRepository->findActivas(),
            'search' => $search,
            'categoriaId' => $categoriaId,
            'dificultadId' => $dificultadId,
            'estado' => $estado,
            'esAlumno' => $esAlumno,
            'hechas' => $hechas,
            'pendientes' => $pendientes,
        ]);
    }

    #[Route('/consejos', name: 'app_psicotecnico_publico_consejos', methods: ['GET'])]
    public function consejos(): Response
    {
        return $this->render('psicotecnico/consejos.html.twig');
    }

    #[Route('/archivo/{id}/realizado', name: 'app_psicotecnico_publico_realizado', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function realizado(
        Request $request,
        ArchivoPsicotecnico $archivo,
        ArchivoPsicotecnicoRepository $archivoRepository,
        RealizacionArchivoPsicotecnicoRepository $realizacionRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        $usuario = $this->getUser();
        if (!$this->esAlumno() || !$usuario instanceof User) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->visibleParaAlumno($archivo)) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('realizar_psico' . $archivo->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'No se pudo guardar el cambio. Vuelve a intentarlo.');

            return $this->redirectToRoute('app_psicotecnico_publico_index', $this->filtrosDesde($request));
        }

        $grupo = $this->archivosDelGrupo($archivo, $archivoRepository);
        $ids = [];
        foreach ($grupo as $item) {
            $id = $item->getId();
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        $existentes = $realizacionRepository->findPorUsuarioYArchivos($usuario, $ids);
        $marcados = [];
        foreach ($existentes as $realizacion) {
            $id = $realizacion->getArchivo()?->getId();
            if ($id !== null) {
                $marcados[$id] = $realizacion;
            }
        }

        $completo = $ids !== [] && count($marcados) === count($ids);
        if ($completo) {
            foreach ($marcados as $realizacion) {
                $entityManager->remove($realizacion);
            }
            $this->addFlash('success', 'Vuelve a estar pendiente.');
        } else {
            foreach ($grupo as $item) {
                $id = $item->getId();
                if ($id !== null && !isset($marcados[$id])) {
                    $realizacion = new RealizacionArchivoPsicotecnico();
                    $realizacion->setArchivo($item);
                    $realizacion->setUsuario($usuario);
                    $entityManager->persist($realizacion);
                }
            }
            $this->addFlash('success', 'Marcado como realizado.');
        }
        $entityManager->flush();

        return $this->redirectToRoute('app_psicotecnico_publico_index', $this->filtrosDesde($request));
    }

    #[Route('/archivo/{id}/abrir', name: 'app_psicotecnico_publico_abrir', methods: ['GET'])]
    public function abrir(
        ArchivoPsicotecnico $archivo,
        ArchivoPsicotecnicoRepository $archivoRepository,
        EntityManagerInterface $entityManager,
        KernelInterface $kernel,
        SluggerInterface $slugger,
    ): Response {
        if (!$this->isGranted('ROLE_PROFESOR') && !$this->visibleParaAlumno($archivo)) {
            throw $this->createNotFoundException();
        }

        $ruta = $this->rutaAbsoluta($archivo->getRutaArchivo(), $kernel);
        if ($ruta === null) {
            throw $this->createNotFoundException();
        }

        $usuario = $this->getUser();
        if ($usuario instanceof User && !$this->isGranted('ROLE_PROFESOR')) {
            $apertura = new AperturaArchivoPsicotecnico();
            $apertura->setArchivo($archivo);
            $apertura->setUsuario($usuario);
            $entityManager->persist($apertura);
            $entityManager->flush();
        }

        [$visible, $fallback] = $this->nombreDescarga($archivo, $archivoRepository, $slugger);
        $response = new BinaryFileResponse($ruta);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, $visible, $fallback);

        return $response;
    }

    private function esAlumno(): bool
    {
        return $this->getUser() instanceof User && !$this->isGranted('ROLE_PROFESOR');
    }

    /**
     * @param list<ArchivoPsicotecnico> $archivos
     * @param array<int, true> $realizados
     */
    private function grupoRealizado(array $archivos, array $realizados): bool
    {
        if ($archivos === []) {
            return false;
        }

        foreach ($archivos as $archivo) {
            $id = $archivo->getId();
            if ($id === null || !isset($realizados[$id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<ArchivoPsicotecnico>
     */
    private function archivosDelGrupo(ArchivoPsicotecnico $archivo, ArchivoPsicotecnicoRepository $repository): array
    {
        $lote = $archivo->getLote();
        if ($lote === null || $lote === '') {
            return [$archivo];
        }

        $grupo = $repository->findByLote($lote);

        return $grupo !== [] ? $grupo : [$archivo];
    }

    /**
     * @return array<string, int|string>
     */
    private function filtrosDesde(Request $request): array
    {
        $payload = $request->getPayload();
        $params = [];
        $search = trim($payload->getString('search'));
        if ($search !== '') {
            $params['search'] = $search;
        }
        foreach (['categoria', 'dificultad'] as $clave) {
            $valor = $payload->get($clave);
            if (is_scalar($valor) && preg_match('/^[1-9]\d*$/', (string) $valor) === 1) {
                $params[$clave] = (int) $valor;
            }
        }
        $estado = $payload->getString('estado');
        if ($estado === 'pendiente' || $estado === 'realizado') {
            $params['estado'] = $estado;
        }

        return $params;
    }

    private function visibleParaAlumno(ArchivoPsicotecnico $archivo): bool
    {
        foreach ($archivo->getCategorias() as $categoria) {
            if ($categoria->isActivo()) {
                return true;
            }
        }

        return false;
    }

    private function rutaAbsoluta(?string $ruta, KernelInterface $kernel): ?string
    {
        if ($ruta === null || !str_starts_with($ruta, '/archivos_psicotecnicos/')) {
            return null;
        }

        $nombre = substr($ruta, strlen('/archivos_psicotecnicos/'));
        if ($nombre === '' || str_contains($nombre, '/') || str_contains($nombre, '\\') || str_contains($nombre, '..')) {
            return null;
        }

        $base = $kernel->getProjectDir() . '/public/archivos_psicotecnicos';
        $path = $base . '/' . $nombre;
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $real = realpath($path);
        $realBase = realpath($base);
        if ($real === false || $realBase === false || !str_starts_with($real, $realBase . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $real;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function nombreDescarga(
        ArchivoPsicotecnico $archivo,
        ArchivoPsicotecnicoRepository $archivoRepository,
        SluggerInterface $slugger,
    ): array {
        $lote = $archivo->getLote();
        $grupo = ($lote !== null && $lote !== '') ? $archivoRepository->findByLote($lote) : [$archivo];
        if ($grupo === []) {
            $grupo = [$archivo];
        }

        $total = count($grupo);
        $indice = 1;
        foreach ($grupo as $posicion => $item) {
            if ($item->getId() !== null && $item->getId() === $archivo->getId()) {
                $indice = $posicion + 1;
                break;
            }
        }

        $titulo = trim((string) $archivo->getNombre());
        $titulo = preg_replace('/[\x00-\x1F\x7F\\\\\/:*?"<>|%]/u', '', $titulo) ?? '';
        $titulo = trim(preg_replace('/\s+/u', ' ', $titulo) ?? '');
        if ($titulo === '' || $titulo === '.' || $titulo === '..') {
            $titulo = 'Archivo';
        }
        if (mb_strlen($titulo) > 120) {
            $titulo = rtrim(mb_substr($titulo, 0, 120));
        }

        $extension = strtolower(pathinfo((string) $archivo->getRutaArchivo(), PATHINFO_EXTENSION));
        $extension = preg_replace('/[^a-z0-9]/', '', $extension) ?? '';

        $visible = $total > 1 ? $titulo . ' (' . $indice . ')' : $titulo;
        if ($extension !== '') {
            $visible .= '.' . $extension;
        }

        $fallback = trim($slugger->slug($titulo)->lower()->toString(), '-');
        if ($fallback === '') {
            $fallback = 'archivo';
        }
        if (strlen($fallback) > 80) {
            $fallback = rtrim(substr($fallback, 0, 80), '-');
        }
        if ($total > 1) {
            $fallback .= '-' . $indice;
        }
        if ($extension !== '') {
            $fallback .= '.' . $extension;
        }

        return [$visible, $fallback];
    }
}
