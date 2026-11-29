<?php

namespace App\Repository;

use App\Entity\DificultadPsicotecnico;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<DificultadPsicotecnico>
 */
class DificultadPsicotecnicoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, DificultadPsicotecnico::class);
    }

    /**
     * @return list<DificultadPsicotecnico>
     */
    public function findOrdenadas(): array
    {
        return $this->createQueryBuilder('d')
            ->orderBy('d.orden', 'ASC')
            ->addOrderBy('d.nombre', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<DificultadPsicotecnico>
     */
    public function findActivas(): array
    {
        return $this->createQueryBuilder('d')
            ->where('d.activo = true')
            ->orderBy('d.orden', 'ASC')
            ->addOrderBy('d.nombre', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
