<?php

namespace App\Repository;

use App\Entity\ExamenPDF;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExamenPDF>
 */
class ExamenPDFRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamenPDF::class);
    }

    /**
     * Obtiene los últimos N exámenes PDF ordenados por fecha de subida descendente
     * @return ExamenPDF[]
     */
    public function findUltimos(int $limit = 10): array
    {
        $ids = $this->createQueryBuilder('e')
            ->select('e.id')
            ->orderBy('e.fechaSubida', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getSingleColumnResult();

        return $this->porIds($ids);
    }

    public function contar(string $texto): int
    {
        $qb = $this->createQueryBuilder('e')
            ->select('COUNT(e.id)');
        $this->filtrarTexto($qb, $texto);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @return ExamenPDF[]
     */
    public function buscar(string $texto, ?int $limite = null): array
    {
        $qb = $this->createQueryBuilder('e')
            ->orderBy('e.fechaSubida', 'DESC')
            ->addOrderBy('e.id', 'DESC');
        $this->filtrarTexto($qb, $texto);
        if ($limite !== null) {
            $qb->setMaxResults(max(0, $limite));
        }

        return $qb->getQuery()->getResult();
    }

    private function filtrarTexto(QueryBuilder $qb, string $texto): void
    {
        $texto = trim($texto);
        if ($texto === '') {
            return;
        }

        $qb->andWhere('e.nombre LIKE :texto OR e.descripcion LIKE :texto')
            ->setParameter('texto', '%'.addcslashes($texto, '%_').'%');
    }

    /**
     * @param list<int|string> $ids
     * @return ExamenPDF[]
     */
    private function porIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->createQueryBuilder('e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('e.fechaSubida', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

//    public function findOneBySomeField($value): ?ExamenPDF
//    {
//        return $this->createQueryBuilder('e')
//            ->andWhere('e.exampleField = :val')
//            ->setParameter('val', $value)
//            ->getQuery()
//            ->getOneOrNullResult()
//        ;
//    }
}
