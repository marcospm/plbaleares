<?php

namespace App\Repository;

use App\Entity\RealizacionExamenPDF;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RealizacionExamenPDF>
 */
class RealizacionExamenPDFRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RealizacionExamenPDF::class);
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
