<?php

namespace App\Repository;

use App\Entity\EjercicioPsicotecnico;
use App\Entity\MensajeEjercicioPsicotecnico;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MensajeEjercicioPsicotecnico>
 */
class MensajeEjercicioPsicotecnicoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MensajeEjercicioPsicotecnico::class);
    }

    /**
     * Reportes del ejercicio, sin las respuestas, con autor y respuestas cargados.
     *
     * @return MensajeEjercicioPsicotecnico[]
     */
    public function findMensajesPrincipales(EjercicioPsicotecnico $ejercicio): array
    {
        return $this->createQueryBuilder('m')
            ->leftJoin('m.respuestas', 'r')
            ->addSelect('r')
            ->leftJoin('m.autor', 'a')
            ->addSelect('a')
            ->leftJoin('r.autor', 'ra')
            ->addSelect('ra')
            ->where('m.ejercicio = :ejercicio')
            ->andWhere('m.mensajePadre IS NULL')
            ->setParameter('ejercicio', $ejercicio)
            ->orderBy('m.fechaCreacion', 'DESC')
            ->addOrderBy('r.fechaCreacion', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
