<?php

namespace App\Repository;

use App\Entity\CategoriaOposicion;
use App\Entity\Pregunta;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Pregunta>
 */
class PreguntaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Pregunta::class);
    }

    /**
     * Obtiene todas las preguntas activas de una plantilla de forma optimizada
     */
    public function findActivasByPlantilla($plantilla): array
    {
        return $this->createQueryBuilder('p')
            ->where('p.plantilla = :plantilla')
            ->andWhere('p.activo = :activo')
            ->andWhere('p.reservadaExamen = false')
            ->setParameter('plantilla', $plantilla)
            ->setParameter('activo', true)
            ->getQuery()
            ->getResult();
    }

    /**
     * Obtiene una pregunta activa aleatoria con tema y ley cargados
     */
    public function findAleatoriaActiva(): ?Pregunta
    {
        // Primero obtener el total de preguntas activas con texto
        // Excluir ley "Accidentes de Tráfico"
        $subquery = $this->getEntityManager()->createQueryBuilder()
            ->select('l2.id')
            ->from('App\Entity\Ley', 'l2')
            ->where('l2.nombre = :nombreLeyExcluida')
            ->setMaxResults(1);

        $total = $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->innerJoin('p.ley', 'l')
            ->where('p.activo = :activo')
            ->andWhere('p.reservadaExamen = false')
            ->andWhere('l.id != (' . $subquery->getDQL() . ')')
            ->andWhere('p.texto IS NOT NULL')
            ->andWhere('p.texto != :vacio')
            ->setParameter('activo', true)
            ->setParameter('nombreLeyExcluida', 'Accidentes de Tráfico')
            ->setParameter('vacio', '')
            ->getQuery()
            ->getSingleScalarResult();

        if ($total == 0) {
            return null;
        }

        // Obtener un offset aleatorio
        $offset = random_int(0, max(0, $total - 1));

        // Obtener la pregunta en esa posición
        $subquery2 = $this->getEntityManager()->createQueryBuilder()
            ->select('l3.id')
            ->from('App\Entity\Ley', 'l3')
            ->where('l3.nombre = :nombreLeyExcluida2')
            ->setMaxResults(1);

        return $this->createQueryBuilder('p')
            ->innerJoin('p.tema', 't')
            ->addSelect('t')
            ->innerJoin('p.ley', 'l')
            ->addSelect('l')
            ->where('p.activo = :activo')
            ->andWhere('p.reservadaExamen = false')
            ->andWhere('t.categoria = :categoria')
            ->andWhere('l.id != (' . $subquery2->getDQL() . ')')
            ->andWhere('p.texto IS NOT NULL')
            ->andWhere('p.texto != :vacio')
            ->setParameter('activo', true)
            ->setParameter('categoria', CategoriaOposicion::POLICIA)
            ->setParameter('nombreLeyExcluida2', 'Accidentes de Tráfico')
            ->setParameter('vacio', '')
            ->orderBy('p.id', 'ASC')
            ->setFirstResult($offset)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Obtiene 20 preguntas activas aleatorias con tema y ley cargados
     * Mezcla preguntas de diferentes leyes
     * @return Pregunta[]
     */
    public function findAleatoriasActivas(int $limit = 20): array
    {
        // Primero obtener solo los IDs de las preguntas activas con texto
        // Esto es mucho más rápido que cargar todas las entidades
        // Excluir ley "Accidentes de Tráfico"
        $subquery = $this->getEntityManager()->createQueryBuilder()
            ->select('l2.id')
            ->from('App\Entity\Ley', 'l2')
            ->where('l2.nombre = :nombreLeyExcluida')
            ->setMaxResults(1);

        $ids = $this->createQueryBuilder('p')
            ->select('p.id')
            ->innerJoin('p.ley', 'l')
            ->where('p.activo = :activo')
            ->andWhere('p.reservadaExamen = false')
            ->andWhere('l.id != (' . $subquery->getDQL() . ')')
            ->andWhere('p.texto IS NOT NULL')
            ->andWhere('p.texto != :vacio')
            ->setParameter('activo', true)
            ->setParameter('nombreLeyExcluida', 'Accidentes de Tráfico')
            ->setParameter('vacio', '')
            ->getQuery()
            ->getResult();

        if (empty($ids)) {
            return [];
        }

        // Convertir a array simple de IDs
        $idsArray = array_map(function($row) {
            return $row['id'];
        }, $ids);

        // Mezclar los IDs para aleatoriedad
        shuffle($idsArray);

        // Tomar solo el número necesario de IDs
        $idsSeleccionados = array_slice($idsArray, 0, min($limit, count($idsArray)));

        if (empty($idsSeleccionados)) {
            return [];
        }

        // Ahora cargar solo las preguntas seleccionadas con sus relaciones
        return $this->createQueryBuilder('p')
            ->innerJoin('p.tema', 't')
            ->addSelect('t')
            ->innerJoin('p.ley', 'l')
            ->addSelect('l')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $idsSeleccionados)
            ->getQuery()
            ->getResult();
    }

    /**
     * Obtiene preguntas activas aleatorias con filtro de dificultad y temas.
     * @param int $limit Número de preguntas a obtener
     * @param string|null $dificultad Dificultad ('facil', 'media', 'dificil') o null para todas
     * @param int[]|null $temaIds Temas seleccionados (obligatorio para filtrar; null = todos)
     * @return Pregunta[]
     */
    public function findAleatoriasActivasPorDificultad(int $limit = 20, ?string $dificultad = null, ?array $temaIds = null): array
    {
        $subquery = $this->getEntityManager()->createQueryBuilder()
            ->select('l2.id')
            ->from('App\Entity\Ley', 'l2')
            ->where('l2.nombre = :nombreLeyExcluida')
            ->setMaxResults(1);

        $qb = $this->createQueryBuilder('p')
            ->select('p.id')
            ->innerJoin('p.tema', 't')
            ->innerJoin('p.ley', 'l')
            ->where('p.activo = :activo')
            ->andWhere('p.reservadaExamen = false')
            ->andWhere('t.activo = :activo')
            ->andWhere('t.categoria = :categoria')
            ->andWhere('l.id != (' . $subquery->getDQL() . ')')
            ->andWhere('p.texto IS NOT NULL')
            ->andWhere('p.texto != :vacio')
            ->setParameter('activo', true)
            ->setParameter('categoria', CategoriaOposicion::POLICIA)
            ->setParameter('nombreLeyExcluida', 'Accidentes de Tráfico')
            ->setParameter('vacio', '');

        if ($temaIds !== null && $temaIds !== []) {
            $qb->andWhere('t.id IN (:temaIds)')
                ->setParameter('temaIds', $temaIds);
        }

        if ($dificultad !== null && $dificultad !== '') {
            $dificultadesValidas = ['facil', 'media', 'dificil'];
            if (in_array(strtolower($dificultad), $dificultadesValidas, true)) {
                $qb->andWhere('p.dificultad = :dificultad')
                   ->setParameter('dificultad', strtolower($dificultad));
            }
        }

        $ids = $qb->getQuery()->getResult();

        if (empty($ids)) {
            return [];
        }

        $idsArray = array_map(function ($row) {
            return $row['id'];
        }, $ids);

        shuffle($idsArray);

        $idsSeleccionados = array_slice($idsArray, 0, min($limit, count($idsArray)));

        if (empty($idsSeleccionados)) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->innerJoin('p.tema', 't')
            ->addSelect('t')
            ->innerJoin('p.ley', 'l')
            ->addSelect('l')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $idsSeleccionados)
            ->getQuery()
            ->getResult();
    }

    /**
     * Obtiene preguntas por sus IDs
     * @param array $ids Array de IDs de preguntas
     * @return Pregunta[]
     */
    public function findByIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->innerJoin('p.tema', 't')
            ->addSelect('t')
            ->innerJoin('p.ley', 'l')
            ->addSelect('l')
            ->leftJoin('p.articulo', 'a')
            ->addSelect('a')
            ->leftJoin('a.ley', 'al')
            ->addSelect('al')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Preguntas activas de uno o varios temas, con relaciones para PDF/examen.
     *
     * @param int[] $temaIds
     * @param string|null $dificultad Si se indica, filtra por esa dificultad e incluye "indeterminado"
     * @return Pregunta[]
     */
    public function findActivasByTemaIds(array $temaIds, ?string $dificultad = null): array
    {
        if ($temaIds === []) {
            return [];
        }

        $qb = $this->createQueryBuilder('p')
            ->innerJoin('p.tema', 't')
            ->addSelect('t')
            ->innerJoin('p.ley', 'l')
            ->addSelect('l')
            ->leftJoin('p.articulo', 'a')
            ->addSelect('a')
            ->where('p.activo = :activo')
            ->andWhere('p.reservadaExamen = false')
            ->andWhere('t.activo = :activo')
            ->andWhere('t.categoria = :categoria')
            ->andWhere('t.id IN (:temaIds)')
            ->andWhere('p.texto IS NOT NULL')
            ->andWhere('p.texto != :vacio')
            ->setParameter('activo', true)
            ->setParameter('categoria', CategoriaOposicion::POLICIA)
            ->setParameter('temaIds', $temaIds)
            ->setParameter('vacio', '');

        if ($dificultad !== null && $dificultad !== '') {
            $qb->andWhere('(p.dificultad = :dificultad OR p.dificultad = :indeterminado)')
                ->setParameter('dificultad', $dificultad)
                ->setParameter('indeterminado', 'indeterminado');
        }

        return $qb->getQuery()->getResult();
    }
}

