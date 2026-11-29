<?php

namespace App\Repository;

use App\Entity\ConfiguracionNota;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ConfiguracionNota>
 */
class ConfiguracionNotaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ConfiguracionNota::class);
    }

    public function actual(): ConfiguracionNota
    {
        $fila = $this->findOneBy([]);
        if ($fila instanceof ConfiguracionNota) {
            return $fila;
        }

        $fila = new ConfiguracionNota();
        $this->getEntityManager()->persist($fila);
        $this->getEntityManager()->flush();

        return $fila;
    }
}
