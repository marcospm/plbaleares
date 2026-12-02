<?php

namespace App\Repository;

use App\Entity\ExamenGratuito;
use App\Entity\NotaExamenGratuito;
use App\Entity\ParticipanteRanking;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<NotaExamenGratuito>
 */
class NotaExamenGratuitoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, NotaExamenGratuito::class);
    }

    public function findUna(ParticipanteRanking $participante, ExamenGratuito $examen): ?NotaExamenGratuito
    {
        return $this->findOneBy([
            'participante' => $participante,
            'examen' => $examen,
        ]);
    }

    /**
     * @param list<int> $examenIds
     * @return list<NotaExamenGratuito>
     */
    public function findPublicadasEn(array $examenIds): array
    {
        if ($examenIds === []) {
            return [];
        }

        return $this->createQueryBuilder('n')
            ->addSelect('p')
            ->addSelect('e')
            ->innerJoin('n.participante', 'p')
            ->innerJoin('n.examen', 'e')
            ->andWhere('e.id IN (:ids)')
            ->setParameter('ids', $examenIds)
            ->orderBy('n.nota', 'DESC')
            ->addOrderBy('n.actualizadaEn', 'ASC')
            ->addOrderBy('n.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
