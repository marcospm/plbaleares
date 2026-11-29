<?php

namespace App\Repository;

use App\Entity\EjercicioPsicotecnico;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<EjercicioPsicotecnico>
 */
class EjercicioPsicotecnicoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, EjercicioPsicotecnico::class);
    }

    /**
     * @return list<array{tipo: string, dificultadId: int, total: int}>
     */
    public function contarAgrupado(): array
    {
        return $this->createQueryBuilder('e')
            ->select('e.tipo AS tipo, d.id AS dificultadId, COUNT(e.id) AS total')
            ->join('e.dificultad', 'd')
            ->where('e.activo = true')
            ->andWhere('d.activo = true')
            ->groupBy('e.tipo')
            ->addGroupBy('d.id')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @return array<int, int>
     */
    public function conteoPorDificultad(): array
    {
        $filas = $this->createQueryBuilder('e')
            ->select('d.id AS id, COUNT(e.id) AS total')
            ->join('e.dificultad', 'd')
            ->groupBy('d.id')
            ->getQuery()
            ->getArrayResult();

        $mapa = [];
        foreach ($filas as $fila) {
            $mapa[(int) $fila['id']] = (int) $fila['total'];
        }

        return $mapa;
    }

    public function contarPorDificultad(int $dificultadId): int
    {
        return (int) $this->createQueryBuilder('e')
            ->select('COUNT(e.id)')
            ->where('e.dificultad = :dificultad')
            ->setParameter('dificultad', $dificultadId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param list<string> $tipos
     *
     * @return array<string, list<int>>
     */
    public function idsActivosPorTipo(array $tipos, int $dificultadId): array
    {
        $porTipo = [];
        foreach ($tipos as $tipo) {
            $porTipo[$tipo] = [];
        }
        if ($tipos === []) {
            return $porTipo;
        }

        $filas = $this->createQueryBuilder('e')
            ->select('e.id AS id, e.tipo AS tipo')
            ->join('e.dificultad', 'd')
            ->where('e.activo = true')
            ->andWhere('d.activo = true')
            ->andWhere('d.id = :dificultad')
            ->andWhere('e.tipo IN (:tipos)')
            ->setParameter('dificultad', $dificultadId)
            ->setParameter('tipos', $tipos)
            ->getQuery()
            ->getArrayResult();

        foreach ($filas as $fila) {
            $porTipo[$fila['tipo']][] = (int) $fila['id'];
        }

        return $porTipo;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<EjercicioPsicotecnico>
     */
    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('e')
            ->join('e.dificultad', 'd')
            ->addSelect('d')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<EjercicioPsicotecnico>
     */
    public function buscar(?string $tipo, ?int $dificultadId, string $texto, int $pagina, int $porPagina): array
    {
        return $this->consulta($tipo, $dificultadId, $texto)
            ->addSelect('d')
            ->orderBy('e.id', 'DESC')
            ->setFirstResult(max(0, ($pagina - 1) * $porPagina))
            ->setMaxResults($porPagina)
            ->getQuery()
            ->getResult();
    }

    public function contar(?string $tipo, ?int $dificultadId, string $texto): int
    {
        return (int) $this->consulta($tipo, $dificultadId, $texto)
            ->select('COUNT(e.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function consulta(?string $tipo, ?int $dificultadId, string $texto): QueryBuilder
    {
        $qb = $this->createQueryBuilder('e')
            ->join('e.dificultad', 'd');

        if ($tipo !== null && $tipo !== '') {
            $qb->andWhere('e.tipo = :tipo')
                ->setParameter('tipo', $tipo);
        }
        if ($dificultadId !== null && $dificultadId > 0) {
            $qb->andWhere('d.id = :dificultad')
                ->setParameter('dificultad', $dificultadId);
        }

        $texto = trim($texto);
        if ($texto !== '') {
            $qb->andWhere('e.enunciado LIKE :texto')
                ->setParameter('texto', '%'.addcslashes($texto, '%_\\').'%');
        }

        return $qb;
    }
}
