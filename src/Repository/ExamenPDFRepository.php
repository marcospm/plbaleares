<?php

namespace App\Repository;

use App\Entity\ExamenPDF;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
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

    /**
     * @return ExamenPDF[]
     */
    public function buscar(string $texto): array
    {
        $qb = $this->createQueryBuilder('e')
            ->orderBy('e.fechaSubida', 'DESC')
            ->addOrderBy('e.id', 'DESC');

        $texto = trim($texto);
        if ($texto !== '') {
            $qb->andWhere('e.nombre LIKE :texto OR e.descripcion LIKE :texto')
                ->setParameter('texto', '%'.addcslashes($texto, '%_').'%');
        }

        return $qb->getQuery()->getResult();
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
