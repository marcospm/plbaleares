<?php

namespace App\Repository;

use App\Entity\ParticipanteRanking;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ParticipanteRanking>
 */
class ParticipanteRankingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ParticipanteRanking::class);
    }

    public function findOneByTokenHash(string $tokenHash): ?ParticipanteRanking
    {
        return $this->findOneBy(['tokenHash' => $tokenHash]);
    }

    public function aliasExiste(string $alias): bool
    {
        return (int) $this->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->andWhere('p.alias = :alias')
            ->setParameter('alias', $alias)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    /**
     * @param list<string> $aliases
     * @return list<string>
     */
    public function aliasesOcupados(array $aliases): array
    {
        if ($aliases === []) {
            return [];
        }

        return $this->createQueryBuilder('p')
            ->select('p.alias')
            ->andWhere('p.alias IN (:aliases)')
            ->setParameter('aliases', array_values($aliases))
            ->getQuery()
            ->getSingleColumnResult();
    }
}
