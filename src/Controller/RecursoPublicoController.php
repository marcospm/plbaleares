<?php

namespace App\Controller;

use App\Entity\CategoriaOposicion;
use App\Entity\ExamenPDF;
use App\Entity\RealizacionExamenPDF;
use App\Entity\User;
use App\Repository\RecursoRepository;
use App\Repository\ExamenPDFRepository;
use App\Repository\ExamenConvocatoriaRepository;
use App\Repository\RealizacionExamenPDFRepository;
use App\Repository\TemaRepository;
use App\Repository\TemaMunicipalRepository;
use App\Repository\MunicipioRepository;
use App\Entity\RecursoEspecifico;
use App\Repository\RecursoEspecificoRepository;
use App\Repository\CategoriaPsicotecnicoRepository;
use App\Service\CalculoNota;
use App\Repository\ConvocatoriaRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/recursos')]
class RecursoPublicoController extends AbstractController
{
    private const EXAMENES_PDF_POR_PAGINA = 10;
    #[Route('/', name: 'app_recurso_publico_index', methods: ['GET'])]
    public function index(
        Request $request,
        ExamenPDFRepository $examenPDFRepository,
        RealizacionExamenPDFRepository $realizacionExamenPDFRepository,
        ExamenConvocatoriaRepository $examenConvocatoriaRepository,
        TemaRepository $temaRepository,
        TemaMunicipalRepository $temaMunicipalRepository,
        MunicipioRepository $municipioRepository,
        RecursoEspecificoRepository $recursoEspecificoRepository,
        ConvocatoriaRepository $convocatoriaRepository,
        CategoriaPsicotecnicoRepository $categoriaPsicotecnicoRepository,
        CalculoNota $calculoNota,
    ): Response {
        $user = $this->getUser();
        $categoria = $user instanceof User ? $user->getCategoria() : CategoriaOposicion::POLICIA;
        $accesoReducido = $categoria !== CategoriaOposicion::POLICIA;

        $recursosEspecificos = [];
        if ($user) {
            $recursosEspecificos = $this->agruparRecursosEspecificos(
                $recursoEspecificoRepository->findByAlumno($user)
            );
        }

        if ($accesoReducido) {
            return $this->render('recurso/publico_index.html.twig', [
                'examenes' => [],
                'examenesConvocatorias' => [],
                'recursosEspecificos' => $recursosEspecificos,
                'temas' => $temaRepository->findActivosByCategoria($categoria),
                'temasPorMunicipio' => [],
                'temasPorConvocatoria' => [],
                'resumenPsicotecnicos' => [],
                'accesoReducido' => true,
                'categoriaLabel' => $categoria->getLabel(),
            ]);
        }

        $busquedaPdf = trim($request->query->getString('q'));
        $estadoPdf = $request->query->getString('estado');
        if (!in_array($estadoPdf, ['pendiente', 'realizado'], true)) {
            $estadoPdf = '';
        }
        $cantidadPdf = $request->query->getInt('n');
        if ($cantidadPdf < self::EXAMENES_PDF_POR_PAGINA) {
            $cantidadPdf = self::EXAMENES_PDF_POR_PAGINA;
        }
        $cantidadPdf = min($cantidadPdf, 1000);
        $esAlumno = $user instanceof User && !$this->isGranted('ROLE_PROFESOR');
        if (!$esAlumno) {
            $estadoPdf = '';
        }
        $hayFiltroPdf = $busquedaPdf !== '' || $estadoPdf !== '';
        $realizadosPdf = $esAlumno && $user instanceof User && $user->getId() !== null
            ? $realizacionExamenPDFRepository->idsPorUsuario($user->getId())
            : [];
        if ($estadoPdf !== '') {
            $esperado = $estadoPdf === 'realizado';
            $examenes = array_values(array_filter(
                $examenPDFRepository->buscar($busquedaPdf),
                static fn (ExamenPDF $examen): bool => isset($realizadosPdf[(int) $examen->getId()]) === $esperado
            ));
            $totalPdf = count($examenes);
            $examenes = array_slice($examenes, 0, $cantidadPdf);
        } else {
            $totalPdf = $examenPDFRepository->contar($busquedaPdf);
            $examenes = $examenPDFRepository->buscar($busquedaPdf, $cantidadPdf);
        }
        $hayMasPdf = $totalPdf > count($examenes);
        
        // Obtener todos los exámenes de otras convocatorias ordenados por fecha de subida descendente
        $examenesConvocatorias = $examenConvocatoriaRepository->createQueryBuilder('e')
            ->orderBy('e.fechaSubida', 'DESC')
            ->getQuery()
            ->getResult();
        
        // Mismos temas activos de siempre: los de Policía, ordenados por ID
        $temas = $temaRepository->findBy(
            ['activo' => true, 'categoria' => CategoriaOposicion::POLICIA],
            ['id' => 'ASC']
        );
        
        // Obtener temas municipales agrupados por convocatoria y municipio
        $temasPorConvocatoria = [];
        $temasPorMunicipio = []; // Municipios que no están en ninguna convocatoria
        $municipiosEnConvocatorias = [];
        
        if ($user) {
            // Obtener convocatorias activas del usuario
            $convocatorias = $convocatoriaRepository->findByUsuario($user);
            
            foreach ($convocatorias as $convocatoria) {
                if (!$convocatoria->isActivo()) {
                    continue;
                }
                
                $temasPorMunicipioConvocatoria = [];
                
                // Obtener municipios de la convocatoria
                // Si el usuario está asignado a la convocatoria, tiene acceso a todos sus municipios
                foreach ($convocatoria->getMunicipios() as $municipio) {
                    if (!$municipio->isActivo()) {
                        continue;
                    }
                    
                    $municipiosEnConvocatorias[] = $municipio->getId();
                    
                    $temasMunicipales = $temaMunicipalRepository->findByMunicipio($municipio);
                    if (count($temasMunicipales) > 0) {
                        $temasPorMunicipioConvocatoria[$municipio->getId()] = [
                            'municipio' => $municipio,
                            'temas' => $temasMunicipales,
                        ];
                    }
                }
                
                // Solo agregar la convocatoria si tiene temas
                if (!empty($temasPorMunicipioConvocatoria)) {
                    $temasPorConvocatoria[$convocatoria->getId()] = [
                        'convocatoria' => $convocatoria,
                        'municipios' => $temasPorMunicipioConvocatoria,
                    ];
                }
            }
            
            // Ya no se muestran municipios que no están en ninguna convocatoria
            // Todos los municipios deben pertenecer a una convocatoria para que los alumnos tengan acceso
        }
        
        return $this->render('recurso/publico_index.html.twig', [
            'examenes' => $examenes,
            'busquedaPdf' => $busquedaPdf,
            'estadoPdf' => $estadoPdf,
            'cantidadPdf' => $cantidadPdf,
            'totalPdf' => $totalPdf,
            'hayMasPdf' => $hayMasPdf,
            'hayFiltroPdf' => $hayFiltroPdf,
            'esAlumno' => $esAlumno,
            'realizadosPdf' => $realizadosPdf,
            'fallosExamen' => $calculoNota->fallosExamen(),
            'examenesConvocatorias' => $examenesConvocatorias,
            'recursosEspecificos' => $recursosEspecificos,
            'temas' => $temas,
            'temasPorMunicipio' => $temasPorMunicipio,
            'temasPorConvocatoria' => $temasPorConvocatoria,
            'resumenPsicotecnicos' => $categoriaPsicotecnicoRepository->resumenVisible(),
            'accesoReducido' => false,
            'categoriaLabel' => $categoria->getLabel(),
        ]);
    }

    /**
     * @param list<RecursoEspecifico> $recursos
     * @return list<array{nombre: string, descripcion: ?string, profesor: mixed, fecha: ?\DateTimeInterface, recursos: list<RecursoEspecifico>}>
     */
    private function agruparRecursosEspecificos(array $recursos): array
    {
        $grupos = [];
        foreach ($recursos as $recurso) {
            $lote = $recurso->getLote();
            $clave = ($lote !== null && $lote !== '') ? 'lote-' . $lote : 'recurso-' . $recurso->getId();
            $grupos[$clave][] = $recurso;
        }

        $resultado = [];
        foreach ($grupos as $items) {
            usort($items, static fn (RecursoEspecifico $a, RecursoEspecifico $b): int => ($a->getId() ?? 0) <=> ($b->getId() ?? 0));
            $primero = $items[0];
            $resultado[] = [
                'nombre' => $this->nombreVisibleDelGrupo($items),
                'descripcion' => $primero->getDescripcion(),
                'profesor' => $primero->getProfesor(),
                'fecha' => $primero->getFechaCreacion(),
                'recursos' => $items,
            ];
        }

        return $resultado;
    }

    #[Route('/examen-pdf/{id}/realizado', name: 'app_recurso_publico_examen_pdf_realizado', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function realizado(
        Request $request,
        ExamenPDF $examen,
        RealizacionExamenPDFRepository $realizacionRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        $usuario = $this->getUser();
        if (!$usuario instanceof User || $this->isGranted('ROLE_PROFESOR')) {
            throw $this->createAccessDeniedException();
        }
        if (!$this->isCsrfTokenValid('realizar_examen_pdf'.$examen->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'No se pudo guardar el cambio. Vuelve a intentarlo.');

            return $this->redirect($this->generateUrl('app_recurso_publico_index', $this->filtrosPdf($request)).'#examenes-pdf');
        }

        $realizacion = $realizacionRepository->findOneBy([
            'usuario' => $usuario,
            'examen' => $examen,
        ]);
        if ($realizacion instanceof RealizacionExamenPDF) {
            $entityManager->remove($realizacion);
            $this->addFlash('success', 'El examen vuelve a estar pendiente.');
        } else {
            $realizacion = new RealizacionExamenPDF();
            $realizacion->setExamen($examen);
            $realizacion->setUsuario($usuario);
            $entityManager->persist($realizacion);
            $this->addFlash('success', 'Examen marcado como realizado.');
        }
        $entityManager->flush();

        return $this->redirect($this->generateUrl('app_recurso_publico_index', $this->filtrosPdf($request)).'#examenes-pdf');
    }

    /**
     * @return array<string, int|string>
     */
    private function filtrosPdf(Request $request): array
    {
        $payload = $request->getPayload();
        $params = [];
        $busqueda = trim($payload->getString('q'));
        if ($busqueda !== '') {
            $params['q'] = $busqueda;
        }
        $estado = $payload->getString('estado');
        if ($estado === 'pendiente' || $estado === 'realizado') {
            $params['estado'] = $estado;
        }
        $cantidad = $payload->getInt('n');
        if ($cantidad > self::EXAMENES_PDF_POR_PAGINA) {
            $params['n'] = min($cantidad, 1000);
        }

        return $params;
    }

    /**
     * @param list<RecursoEspecifico> $recursos
     */
    private function nombreVisibleDelGrupo(array $recursos): string
    {
        return $recursos[0]->getNombreBase();
    }
}

