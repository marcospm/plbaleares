<?php

namespace App\Repository;

use App\Entity\Examen;
use App\Service\CalculoNota;
use App\Entity\Pregunta;
use App\Entity\PreguntaMunicipal;
use App\Entity\User;
use App\Entity\Municipio;
use App\Entity\Tema;
use App\Entity\TemaMunicipal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Cache\CacheItemPoolInterface;

/**
 * @extends ServiceEntityRepository<Examen>
 */
class ExamenRepository extends ServiceEntityRepository
{
    private ?CacheItemPoolInterface $cache = null;
    private ?ConfiguracionRankingRepository $configuracionRankingRepository = null;

    public function __construct(
        ManagerRegistry $registry,
        ?CacheItemPoolInterface $cache = null,
        ?ConfiguracionRankingRepository $configuracionRankingRepository = null,
        private ?CalculoNota $calculoNota = null,
    ) {
        parent::__construct($registry, Examen::class);
        $this->cache = $cache;
        $this->configuracionRankingRepository = $configuracionRankingRepository;
    }

    /**
     * Fecha a partir de la cual cuentan los exámenes para ranking (null = sin corte).
     */
    public function getFechaCorteRanking(): ?\DateTimeInterface
    {
        if ($this->configuracionRankingRepository === null) {
            return null;
        }

        return $this->configuracionRankingRepository->getFechaCorte();
    }

    private function getRankingCacheSuffix(): string
    {
        $fechaCorte = $this->getFechaCorteRanking();

        return $fechaCorte ? 'corte_' . $fechaCorte->format('Ymd') : 'sin_corte';
    }

    /**
     * @param \Doctrine\ORM\QueryBuilder $qb
     */
    private function aplicarFechaCorteRanking($qb, string $alias = 'e'): void
    {
        $fechaCorte = $this->getFechaCorteRanking();
        if ($fechaCorte === null) {
            return;
        }

        $inicio = \DateTime::createFromInterface($fechaCorte)->setTime(0, 0, 0);
        $qb->andWhere($alias . '.fecha >= :fechaCorteRanking')
            ->setParameter('fechaCorteRanking', $inicio);
    }

    /**
     * @return Examen[] Returns an array of Examen objects
     */
    public function findByUsuario(User $usuario, int $limit = 10): array
    {
        return $this->createQueryBuilder('e')
            ->leftJoin('e.usuario', 'u')
            ->addSelect('u')
            ->leftJoin('e.municipio', 'm')
            ->addSelect('m')
            ->leftJoin('e.convocatoria', 'c')
            ->addSelect('c')
            ->leftJoin('e.examenSemanal', 'es')
            ->addSelect('es')
            ->andWhere('e.usuario = :usuario')
            ->setParameter('usuario', $usuario)
            ->orderBy('e.fecha', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function getEstadisticasUsuario(User $usuario): array
    {
        if (!$this->cache) {
            // Sin caché, consulta directa
            $qb = $this->createQueryBuilder('e')
                ->select('COUNT(e.id) as total', 'AVG(e.nota) as promedio', 'MAX(e.nota) as mejorNota')
                ->andWhere('e.usuario = :usuario')
                ->setParameter('usuario', $usuario)
                ->getQuery()
                ->getSingleResult();

            return [
                'total' => (int) $qb['total'],
                'promedio' => $qb['promedio'] ? round((float) $qb['promedio'], 2) : 0,
                'mejorNota' => $qb['mejorNota'] ? round((float) $qb['mejorNota'], 2) : 0,
            ];
        }
        
        $cacheKey = 'estadisticas_usuario_' . $usuario->getId();
        $item = $this->cache->getItem($cacheKey);
        
        if ($item->isHit()) {
            return $item->get();
        }
        
        // Consulta a la base de datos
        $qb = $this->createQueryBuilder('e')
            ->select('COUNT(e.id) as total', 'AVG(e.nota) as promedio', 'MAX(e.nota) as mejorNota')
            ->andWhere('e.usuario = :usuario')
            ->setParameter('usuario', $usuario)
            ->getQuery()
            ->getSingleResult();

        $result = [
            'total' => (int) $qb['total'],
            'promedio' => $qb['promedio'] ? round((float) $qb['promedio'], 2) : 0,
            'mejorNota' => $qb['mejorNota'] ? round((float) $qb['mejorNota'], 2) : 0,
        ];
        
        // Guardar en caché
        $item->set($result);
        $item->expiresAfter(900); // 15 minutos
        $this->cache->save($item);
        
        return $result;
    }

    /**
     * Calcula la nota sobre 20 basándose en aciertos, errores y en blanco
     * Usa la misma fórmula que se usa para calcular la nota de un examen individual
     */
    private function calcularNotaDesdeAciertosErrores(int $aciertos, int $errores, int $enBlanco): float
    {
        $totalPreguntas = $aciertos + $errores + $enBlanco;
        
        if ($totalPreguntas <= 0) {
            return 0.0;
        }
        
        if ($this->calculoNota instanceof CalculoNota) {
            return $this->calculoNota->notaExamen($aciertos, $errores, $totalPreguntas);
        }

        $puntosPorAcierto = 20 / $totalPreguntas;
        $nota = ($aciertos * $puntosPorAcierto) - ($errores * ($puntosPorAcierto / 4));

        return max(0, min(20, round($nota, 2)));
    }

    /**
     * Arma el ranking a partir de filas ya ordenadas por usuario y fecha descendente.
     * Cada fila trae solo aciertos, errores y en blanco, sin las respuestas.
     *
     * @param list<array<string, mixed>> $filas
     * @return list<array{usuario: User, notaMedia: float, cantidadExamenes: int}>
     */
    private function rankingDesdeFilas(array $filas, int $cantidadExamenes): array
    {
        $porUsuario = [];
        $vistos = [];
        foreach ($filas as $fila) {
            $examenId = (int) $fila['examenId'];
            if (isset($vistos[$examenId])) {
                continue;
            }
            $vistos[$examenId] = true;

            $usuarioId = (int) $fila['usuarioId'];
            if (!isset($porUsuario[$usuarioId])) {
                $porUsuario[$usuarioId] = [];
            }
            if (count($porUsuario[$usuarioId]) >= $cantidadExamenes) {
                continue;
            }
            $porUsuario[$usuarioId][] = $fila;
        }

        if ($porUsuario === []) {
            return [];
        }

        $usuarios = $this->getEntityManager()->createQueryBuilder()
            ->select('u')
            ->from(User::class, 'u')
            ->where('u.id IN (:ids)')
            ->setParameter('ids', array_keys($porUsuario))
            ->getQuery()
            ->getResult();

        $usuariosPorId = [];
        foreach ($usuarios as $usuario) {
            $usuariosPorId[$usuario->getId()] = $usuario;
        }

        $ranking = [];
        foreach ($porUsuario as $usuarioId => $examenesUsuario) {
            $usuario = $usuariosPorId[$usuarioId] ?? null;
            if ($usuario === null) {
                continue;
            }

            $totalAciertos = 0;
            $totalErrores = 0;
            $totalEnBlanco = 0;
            foreach ($examenesUsuario as $examen) {
                $totalAciertos += (int) $examen['aciertos'];
                $totalErrores += (int) $examen['errores'];
                $totalEnBlanco += (int) $examen['enBlanco'];
            }

            $ranking[] = [
                'usuario' => $usuario,
                'notaMedia' => $this->calcularNotaDesdeAciertosErrores($totalAciertos, $totalErrores, $totalEnBlanco),
                'cantidadExamenes' => count($examenesUsuario),
            ];
        }

        usort($ranking, function ($a, $b) {
            if ($a['notaMedia'] == $b['notaMedia']) {
                return 0;
            }

            return ($a['notaMedia'] > $b['notaMedia']) ? -1 : 1;
        });

        return $ranking;
    }

    /**
     * Calcula la nota media desde una lista de exámenes sumando aciertos, errores y en blanco
     * @param Examen[] $examenes
     * @return float|null
     */
    public function calcularNotaMediaDesdeExamenes(array $examenes): ?float
    {
        if (empty($examenes)) {
            return null;
        }

        // Sumar todos los aciertos, errores y en blanco
        $totalAciertos = 0;
        $totalErrores = 0;
        $totalEnBlanco = 0;

        foreach ($examenes as $examen) {
            $totalAciertos += $examen->getAciertos();
            $totalErrores += $examen->getErrores();
            $totalEnBlanco += $examen->getEnBlanco();
        }

        // Calcular nota sobre 20
        return $this->calcularNotaDesdeAciertosErrores($totalAciertos, $totalErrores, $totalEnBlanco);
    }

    /**
     * Obtiene la nota media de un usuario para los últimos N exámenes de una dificultad específica
     * Calcula la nota sumando todos los aciertos, errores y en blanco de los exámenes
     * Si se proporciona un tema, solo considera exámenes íntegramente de ese tema (que tengan exactamente ese tema único)
     */
    public function getNotaMediaUsuario(User $usuario, string $dificultad, int $cantidadExamenes, ?Tema $tema = null): ?float
    {
        $qb = $this->createQueryBuilder('e')
            ->where('e.usuario = :usuario')
            ->andWhere('e.dificultad = :dificultad')
            ->andWhere('e.municipio IS NULL')
            ->setParameter('usuario', $usuario)
            ->setParameter('dificultad', $dificultad);

        $this->aplicarFechaCorteRanking($qb);

        // Si hay tema, filtrar por tema
        if ($tema !== null) {
            $qb->innerJoin('e.temas', 't')
               ->andWhere('t.id = :temaId')
               ->setParameter('temaId', $tema->getId())
               ->groupBy('e.id')
               ->having('COUNT(t.id) = 1');
        }

        $qb->orderBy('e.fecha', 'DESC')
           ->setMaxResults($tema !== null ? $cantidadExamenes * 2 : $cantidadExamenes);

        $examenes = $qb->getQuery()->getResult();

        // Si hay tema, filtrar solo exámenes íntegramente de ese tema
        if ($tema !== null) {
            $examenes = array_filter($examenes, function($examen) use ($tema) {
                return $examen->getTemas()->count() === 1 && $examen->getTemas()->contains($tema);
            });
            // Tomar solo los primeros N después del filtro
            $examenes = array_slice($examenes, 0, $cantidadExamenes);
        }

        if (empty($examenes)) {
            return null;
        }

        // Sumar todos los aciertos, errores y en blanco
        $totalAciertos = 0;
        $totalErrores = 0;
        $totalEnBlanco = 0;

        foreach ($examenes as $examen) {
            $totalAciertos += $examen->getAciertos();
            $totalErrores += $examen->getErrores();
            $totalEnBlanco += $examen->getEnBlanco();
        }

        // Calcular nota sobre 20
        $notaMedia = $this->calcularNotaDesdeAciertosErrores($totalAciertos, $totalErrores, $totalEnBlanco);
        
        // Guardar en caché
        if ($this->cache) {
            $temaId = $tema ? $tema->getId() : 'all';
            $cacheKey = 'nota_media_' . $usuario->getId() . '_' . $dificultad . '_' . $cantidadExamenes . '_' . $temaId . '_' . $this->getRankingCacheSuffix();
            $item = $this->cache->getItem($cacheKey);
            $item->set($notaMedia);
            $item->expiresAfter(1800); // 30 minutos
            $this->cache->save($item);
        }
        
        return $notaMedia;
    }

    /**
     * Obtiene el ranking de usuarios según su nota media de los últimos N exámenes por dificultad
     * OPTIMIZADO: Usa una sola consulta SQL en lugar de N+1 queries
     * Si se proporciona un tema, solo considera exámenes íntegramente de ese tema
     * @return array Array con ['usuario' => User, 'notaMedia' => float, 'cantidadExamenes' => int]
     */
    public function getRankingPorDificultad(string $dificultad, int $cantidadExamenes, ?Tema $tema = null): array
    {
        // Cache key único para este ranking
        $temaId = $tema ? $tema->getId() : 'all';
        $cacheKey = sprintf('ranking_dificultad_%s_%d_%s_%s', $dificultad, $cantidadExamenes, $temaId, $this->getRankingCacheSuffix());
        
        if ($this->cache) {
            $cacheItem = $this->cache->getItem($cacheKey);
            if ($cacheItem->isHit()) {
                return $cacheItem->get();
            }
        }
        $qb = $this->createQueryBuilder('e')
            ->select('e.id AS examenId, IDENTITY(e.usuario) AS usuarioId, e.aciertos AS aciertos, e.errores AS errores, e.enBlanco AS enBlanco')
            ->innerJoin('e.usuario', 'u')
            ->where('e.dificultad = :dificultad')
            ->andWhere('e.municipio IS NULL')
            ->andWhere('u.activo = :activo')
            ->setParameter('dificultad', $dificultad)
            ->setParameter('activo', true)
            ->orderBy('e.usuario', 'ASC')
            ->addOrderBy('e.fecha', 'DESC');

        $this->aplicarFechaCorteRanking($qb);

        if ($tema !== null) {
            $qb->andWhere('SIZE(e.temas) = 1')
               ->andWhere(':tema MEMBER OF e.temas')
               ->setParameter('tema', $tema);
        }

        $ranking = $this->rankingDesdeFilas($qb->getQuery()->getArrayResult(), $cantidadExamenes);

        // Guardar en caché
        if ($this->cache) {
            $cacheItem->set($ranking);
            $cacheItem->expiresAfter(1800); // 30 minutos
            $this->cache->save($cacheItem);
        }

        return $ranking;
    }

    /**
     * Obtiene la posición de un usuario en el ranking por dificultad
     * Con caché para mejorar rendimiento
     */
    public function getPosicionUsuario(User $usuario, string $dificultad, int $cantidadExamenes, ?Tema $tema = null): ?int
    {
        // Generar clave de caché única
        $temaId = $tema ? $tema->getId() : 'all';
        $cacheKey = 'posicion_' . $usuario->getId() . '_' . $dificultad . '_' . $cantidadExamenes . '_' . $temaId . '_' . $this->getRankingCacheSuffix();
        
        if ($this->cache) {
            $item = $this->cache->getItem($cacheKey);
            if ($item->isHit()) {
                return $item->get();
            }
        }
        
        // Obtener ranking (ya tiene su propio caché)
        $ranking = $this->getRankingPorDificultad($dificultad, $cantidadExamenes, $tema);
        
        $posicion = null;
        foreach ($ranking as $index => $entry) {
            if ($entry['usuario']->getId() === $usuario->getId()) {
                $posicion = $index + 1; // Posición (empezando en 1)
                break;
            }
        }
        
        // Guardar en caché (incluso si es null)
        if ($this->cache) {
            $item = $this->cache->getItem($cacheKey);
            $item->set($posicion);
            $item->expiresAfter(1800); // 30 minutos
            $this->cache->save($item);
        }
        
        return $posicion;
    }

    /**
     * Obtiene la nota media de un usuario para los últimos N exámenes de un municipio específico
     * Si se proporciona un tema municipal, solo considera exámenes íntegramente de ese tema
     */
    public function getNotaMediaUsuarioPorMunicipio(User $usuario, Municipio $municipio, string $dificultad, int $cantidadExamenes, ?TemaMunicipal $temaMunicipal = null): ?float
    {
        $qb = $this->createQueryBuilder('e')
            ->where('e.usuario = :usuario')
            ->andWhere('e.municipio = :municipio')
            ->andWhere('e.dificultad = :dificultad')
            ->setParameter('usuario', $usuario)
            ->setParameter('municipio', $municipio)
            ->setParameter('dificultad', $dificultad);

        $this->aplicarFechaCorteRanking($qb);

        // Si hay un tema municipal específico, filtrar solo exámenes íntegramente de ese tema
        if ($temaMunicipal !== null) {
            $qb->innerJoin('e.temasMunicipales', 'tm')
               ->andWhere('tm.id = :temaMunicipalId')
               ->setParameter('temaMunicipalId', $temaMunicipal->getId())
               ->groupBy('e.id')
               ->having('COUNT(tm.id) = 1'); // Solo exámenes con exactamente 1 tema municipal (ese tema)
        }

        $qb->orderBy('e.fecha', 'DESC')
           ->setMaxResults($cantidadExamenes);

        $examenes = $qb->getQuery()->getResult();

        // Filtrar en PHP para asegurar que solo sean exámenes íntegramente del tema municipal
        if ($temaMunicipal !== null) {
            $examenes = array_filter($examenes, function($examen) use ($temaMunicipal) {
                return $examen->getTemasMunicipales()->count() === 1 && $examen->getTemasMunicipales()->contains($temaMunicipal);
            });
        }

        if (empty($examenes)) {
            return null;
        }

        // Sumar todos los aciertos, errores y en blanco
        $totalAciertos = 0;
        $totalErrores = 0;
        $totalEnBlanco = 0;

        foreach ($examenes as $examen) {
            $totalAciertos += $examen->getAciertos();
            $totalErrores += $examen->getErrores();
            $totalEnBlanco += $examen->getEnBlanco();
        }

        // Calcular nota sobre 20
        return $this->calcularNotaDesdeAciertosErrores($totalAciertos, $totalErrores, $totalEnBlanco);
    }

    /**
     * Obtiene el ranking de usuarios según su nota media de los últimos N exámenes por municipio y dificultad
     * OPTIMIZADO: Usa una sola consulta SQL en lugar de N+1 queries
     * Si se proporciona un tema municipal, solo considera exámenes íntegramente de ese tema
     * @return array Array con ['usuario' => User, 'notaMedia' => float, 'cantidadExamenes' => int]
     */
    public function getRankingPorMunicipioYDificultad(Municipio $municipio, string $dificultad, int $cantidadExamenes, ?TemaMunicipal $temaMunicipal = null): array
    {
        // Cache key único para este ranking
        $temaMunicipalId = $temaMunicipal ? $temaMunicipal->getId() : 'all';
        $cacheKey = sprintf('ranking_municipio_%d_%s_%d_%s_%s', $municipio->getId(), $dificultad, $cantidadExamenes, $temaMunicipalId, $this->getRankingCacheSuffix());
        
        $cacheItem = null;
        if ($this->cache) {
            $cacheItem = $this->cache->getItem($cacheKey);
            if ($cacheItem->isHit()) {
                return $cacheItem->get();
            }
        }

        // Obtener todos los exámenes relevantes en una sola consulta con eager loading de usuario
        // Solo usuarios que tienen acceso a este municipio
        $qb = $this->createQueryBuilder('e')
            ->innerJoin('e.usuario', 'u')
            ->addSelect('u')
            ->innerJoin('u.convocatorias', 'c')
            ->innerJoin('c.municipios', 'm')
            ->leftJoin('e.temasMunicipales', 'tm')
            ->addSelect('tm')
            ->where('e.municipio = :municipio')
            ->andWhere('e.dificultad = :dificultad')
            ->andWhere('u.activo = :activo')
            ->andWhere('c.activo = :convocatoriaActiva')
            ->andWhere('m.id = :municipioId')
            ->setParameter('municipio', $municipio)
            ->setParameter('dificultad', $dificultad)
            ->setParameter('activo', true)
            ->setParameter('convocatoriaActiva', true)
            ->setParameter('municipioId', $municipio->getId())
            ->orderBy('e.usuario', 'ASC')
            ->addOrderBy('e.fecha', 'DESC');

        $this->aplicarFechaCorteRanking($qb);

        if ($temaMunicipal !== null) {
            $qb->andWhere('tm.id = :temaMunicipalId')
               ->setParameter('temaMunicipalId', $temaMunicipal->getId());
        }

        $examenes = $qb->getQuery()->getResult();

        // Si hay tema municipal, filtrar solo exámenes íntegramente de ese tema
        if ($temaMunicipal !== null) {
            $examenes = array_filter($examenes, function($examen) use ($temaMunicipal) {
                return $examen->getTemasMunicipales()->count() === 1 && $examen->getTemasMunicipales()->contains($temaMunicipal);
            });
        }

        // Agrupar exámenes por usuario y calcular promedio de los últimos N
        $examenesPorUsuario = [];
        foreach ($examenes as $examen) {
            $usuarioId = $examen->getUsuario()->getId();
            if (!isset($examenesPorUsuario[$usuarioId])) {
                $examenesPorUsuario[$usuarioId] = [
                    'usuario' => $examen->getUsuario(),
                    'examenes' => []
                ];
            }
            $examenesPorUsuario[$usuarioId]['examenes'][] = $examen;
        }

        // Calcular nota media para cada usuario (solo últimos N exámenes)
        // Sumar todos los aciertos, errores y en blanco de todos los exámenes
        $ranking = [];
        foreach ($examenesPorUsuario as $data) {
            $examenesUsuario = array_slice($data['examenes'], 0, $cantidadExamenes);
            
            if (empty($examenesUsuario)) {
                continue;
            }

            // Sumar todos los aciertos, errores y en blanco
            $totalAciertos = 0;
            $totalErrores = 0;
            $totalEnBlanco = 0;

            foreach ($examenesUsuario as $examen) {
                $totalAciertos += $examen->getAciertos();
                $totalErrores += $examen->getErrores();
                $totalEnBlanco += $examen->getEnBlanco();
            }

            // Calcular nota sobre 20
            $notaMedia = $this->calcularNotaDesdeAciertosErrores($totalAciertos, $totalErrores, $totalEnBlanco);

            $ranking[] = [
                'usuario' => $data['usuario'],
                'notaMedia' => $notaMedia,
                'cantidadExamenes' => count($examenesUsuario),
            ];
        }

        // Ordenar por nota media descendente
        usort($ranking, function($a, $b) {
            if ($a['notaMedia'] == $b['notaMedia']) {
                return 0;
            }
            return ($a['notaMedia'] > $b['notaMedia']) ? -1 : 1;
        });

        // Guardar en cache (TTL: 10 minutos para rankings)
        if ($this->cache && $cacheItem) {
            $cacheItem->set($ranking);
            $cacheItem->expiresAfter(600); // 10 minutos
            $this->cache->save($cacheItem);
        }

        return $ranking;
    }

    /**
     * Obtiene la posición de un usuario en el ranking por municipio y dificultad
     */
    public function getPosicionUsuarioPorMunicipio(User $usuario, Municipio $municipio, string $dificultad, int $cantidadExamenes, ?TemaMunicipal $temaMunicipal = null): ?int
    {
        $ranking = $this->getRankingPorMunicipioYDificultad($municipio, $dificultad, $cantidadExamenes, $temaMunicipal);
        
        foreach ($ranking as $index => $entry) {
            if ($entry['usuario']->getId() === $usuario->getId()) {
                return $index + 1; // Posición (empezando en 1)
            }
        }

        return null; // Usuario no está en el ranking
    }

    /**
     * Obtiene estadísticas de un usuario para un municipio específico
     */
    public function getEstadisticasUsuarioPorMunicipio(User $usuario, Municipio $municipio): array
    {
        $qb = $this->createQueryBuilder('e')
            ->select('COUNT(e.id) as total', 'AVG(e.nota) as promedio', 'MAX(e.nota) as mejorNota')
            ->andWhere('e.usuario = :usuario')
            ->andWhere('e.municipio = :municipio')
            ->setParameter('usuario', $usuario)
            ->setParameter('municipio', $municipio)
            ->getQuery()
            ->getSingleResult();

        return [
            'total' => (int) $qb['total'],
            'promedio' => $qb['promedio'] ? round((float) $qb['promedio'], 2) : 0,
            'mejorNota' => $qb['mejorNota'] ? round((float) $qb['mejorNota'], 2) : 0,
        ];
    }

    /**
     * Obtiene la nota media de un usuario para los últimos N exámenes de una convocatoria específica
     * Calcula la nota sumando todos los aciertos, errores y en blanco de los exámenes
     */
    public function getNotaMediaUsuarioPorConvocatoria(User $usuario, \App\Entity\Convocatoria $convocatoria, string $dificultad, int $cantidadExamenes, ?\App\Entity\Municipio $municipio = null): ?float
    {
        $qb = $this->createQueryBuilder('e')
            ->where('e.usuario = :usuario')
            ->andWhere('e.convocatoria = :convocatoria')
            ->andWhere('e.dificultad = :dificultad')
            ->setParameter('usuario', $usuario)
            ->setParameter('convocatoria', $convocatoria)
            ->setParameter('dificultad', $dificultad);

        $this->aplicarFechaCorteRanking($qb);
        
        if ($municipio) {
            $qb->andWhere('e.municipio = :municipio')
               ->setParameter('municipio', $municipio);
        }
        
        $qb->orderBy('e.fecha', 'DESC')
           ->setMaxResults($cantidadExamenes);

        $examenes = $qb->getQuery()->getResult();

        if (empty($examenes)) {
            return null;
        }

        // Sumar todos los aciertos, errores y en blanco
        $totalAciertos = 0;
        $totalErrores = 0;
        $totalEnBlanco = 0;

        foreach ($examenes as $examen) {
            $totalAciertos += $examen->getAciertos();
            $totalErrores += $examen->getErrores();
            $totalEnBlanco += $examen->getEnBlanco();
        }

        // Calcular nota sobre 20
        return $this->calcularNotaDesdeAciertosErrores($totalAciertos, $totalErrores, $totalEnBlanco);
    }

    /**
     * Obtiene el ranking de usuarios según su nota media de los últimos N exámenes por convocatoria y dificultad
     * OPTIMIZADO: Usa una sola consulta SQL en lugar de N+1 queries
     * @return array Array con ['usuario' => User, 'notaMedia' => float, 'cantidadExamenes' => int]
     */
    public function getRankingPorConvocatoriaYDificultad(\App\Entity\Convocatoria $convocatoria, string $dificultad, int $cantidadExamenes, ?\App\Entity\Municipio $municipio = null): array
    {
        // Cache key único para este ranking
        $municipioId = $municipio ? $municipio->getId() : 'all';
        $cacheKey = sprintf('ranking_convocatoria_%d_%s_%d_%s_%s', $convocatoria->getId(), $dificultad, $cantidadExamenes, $municipioId, $this->getRankingCacheSuffix());
        
        if ($this->cache) {
            $cacheItem = $this->cache->getItem($cacheKey);
            if ($cacheItem->isHit()) {
                return $cacheItem->get();
            }
        }
        $qb = $this->createQueryBuilder('e')
            ->select('e.id AS examenId, IDENTITY(e.usuario) AS usuarioId, e.aciertos AS aciertos, e.errores AS errores, e.enBlanco AS enBlanco')
            ->innerJoin('e.usuario', 'u')
            ->innerJoin('u.convocatorias', 'c')
            ->where('e.convocatoria = :convocatoria')
            ->andWhere('e.dificultad = :dificultad')
            ->andWhere('u.activo = :activo')
            ->andWhere('c.id = :convocatoriaId')
            ->setParameter('convocatoria', $convocatoria)
            ->setParameter('dificultad', $dificultad)
            ->setParameter('activo', true)
            ->setParameter('convocatoriaId', $convocatoria->getId())
            ->orderBy('e.usuario', 'ASC')
            ->addOrderBy('e.fecha', 'DESC');

        $this->aplicarFechaCorteRanking($qb);

        if ($municipio) {
            $qb->andWhere('e.municipio = :municipio')
               ->setParameter('municipio', $municipio);
        }

        $ranking = $this->rankingDesdeFilas($qb->getQuery()->getArrayResult(), $cantidadExamenes);

        // Guardar en cache (TTL: 10 minutos para rankings)
        if ($this->cache && $cacheItem) {
            $cacheItem->set($ranking);
            $cacheItem->expiresAfter(600); // 10 minutos
            $this->cache->save($cacheItem);
        }

        return $ranking;
    }

    /**
     * Obtiene la posición de un usuario en el ranking por convocatoria y dificultad
     */
    public function getPosicionUsuarioPorConvocatoria(User $usuario, \App\Entity\Convocatoria $convocatoria, string $dificultad, int $cantidadExamenes, ?\App\Entity\Municipio $municipio = null): ?int
    {
        $ranking = $this->getRankingPorConvocatoriaYDificultad($convocatoria, $dificultad, $cantidadExamenes, $municipio);
        
        foreach ($ranking as $index => $entry) {
            if ($entry['usuario']->getId() === $usuario->getId()) {
                return $index + 1; // Posición (empezando en 1)
            }
        }

        return null; // Usuario no está en el ranking
    }

    /**
     * Preguntas cuyo último intento contestado (A-D) fue incorrecto.
     * Un acierto posterior las saca de la lista. Una respuesta en blanco no cambia el estado.
     *
     * @return int[]
     */
    public function findIdsPreguntasFalladas(User $usuario, bool $esMunicipal): array
    {
        $qb = $this->createQueryBuilder('e')
            ->select('e.id', 'e.respuestas')
            ->leftJoin('e.municipio', 'm')
            ->leftJoin('e.convocatoria', 'c')
            ->andWhere('e.usuario = :usuario')
            ->setParameter('usuario', $usuario)
            ->orderBy('e.fecha', 'ASC')
            ->addOrderBy('e.id', 'ASC');

        if ($esMunicipal) {
            $qb->andWhere('(m.id IS NOT NULL OR c.id IS NOT NULL)');
        } else {
            $qb->andWhere('m.id IS NULL AND c.id IS NULL');
        }

        $examenes = $qb->getQuery()->getArrayResult();
        $ultimaRespuesta = [];

        foreach ($examenes as $examen) {
            $respuestas = $examen['respuestas'] ?? [];
            if (!is_array($respuestas)) {
                continue;
            }
            foreach ($respuestas as $preguntaId => $respuesta) {
                $respuesta = strtoupper(trim((string) $respuesta));
                if (!in_array($respuesta, ['A', 'B', 'C', 'D'], true)) {
                    continue;
                }
                $id = (int) $preguntaId;
                if ($id > 0) {
                    $ultimaRespuesta[$id] = $respuesta;
                }
            }
        }

        if ($ultimaRespuesta === []) {
            return [];
        }

        $clase = $esMunicipal ? PreguntaMunicipal::class : Pregunta::class;
        $correctas = [];
        foreach (array_chunk(array_keys($ultimaRespuesta), 1000) as $lote) {
            $filas = $this->getEntityManager()->createQueryBuilder()
                ->select('p.id AS id', 'p.respuestaCorrecta AS respuestaCorrecta')
                ->from($clase, 'p')
                ->where('p.id IN (:ids)')
                ->setParameter('ids', $lote)
                ->getQuery()
                ->getArrayResult();
            foreach ($filas as $fila) {
                $correctas[(int) $fila['id']] = strtoupper(trim((string) ($fila['respuestaCorrecta'] ?? '')));
            }
        }

        $falladas = [];
        foreach ($ultimaRespuesta as $id => $respuesta) {
            $correcta = $correctas[$id] ?? '';
            if ($correcta !== '' && $respuesta !== $correcta) {
                $falladas[] = $id;
            }
        }

        return $falladas;
    }

    /**
     * Preguntas que algún alumno ya ha contestado, en un examen terminado o a medias.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    public function idsConRespuesta(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => (int) $id, $ids),
            static fn (int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $condiciones = [];
        $params = [];
        foreach ($ids as $indice => $id) {
            $condiciones[] = 'JSON_EXTRACT(respuestas, :ruta'.$indice.') IS NOT NULL';
            $params['ruta'.$indice] = '$."'.$id.'"';
        }
        $where = implode(' OR ', $condiciones);
        $conexion = $this->getEntityManager()->getConnection();
        $filas = array_merge(
            $conexion->fetchFirstColumn('SELECT respuestas FROM examen WHERE '.$where, $params),
            $conexion->fetchFirstColumn("SELECT respuestas FROM examen_borrador WHERE tipo_examen <> 'psicotecnico' AND (".$where.')', $params)
        );

        $buscados = array_fill_keys($ids, true);
        $hechas = [];
        foreach ($filas as $json) {
            $respuestas = is_string($json) ? json_decode($json, true) : $json;
            if (!is_array($respuestas)) {
                continue;
            }
            foreach ($respuestas as $preguntaId => $respuesta) {
                $preguntaId = (int) $preguntaId;
                $letra = strtoupper(trim((string) $respuesta));
                if (isset($buscados[$preguntaId]) && in_array($letra, ['A', 'B', 'C', 'D'], true)) {
                    $hechas[$preguntaId] = true;
                }
            }
        }

        return array_map(static fn ($id): int => (int) $id, array_keys($hechas));
    }
}

