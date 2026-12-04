<?php

namespace App\Repository;

use App\Entity\RealizacionExamenSemanal;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RealizacionExamenSemanal>
 */
class RealizacionExamenSemanalRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RealizacionExamenSemanal::class);
    }

    /**
     * @return array<int, true>
     */
    public function idsPorUsuario(int $usuarioId): array
    {
        $filas = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.examen) AS examenId')
            ->where('r.usuario = :usuario')
            ->setParameter('usuario', $usuarioId)
            ->getQuery()
            ->getScalarResult();

        $ids = [];
        foreach ($filas as $fila) {
            $ids[(int) $fila['examenId']] = true;
        }

        return $ids;
    }
}
