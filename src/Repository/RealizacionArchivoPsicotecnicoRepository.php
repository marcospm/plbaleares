<?php

namespace App\Repository;

use App\Entity\RealizacionArchivoPsicotecnico;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RealizacionArchivoPsicotecnico>
 */
class RealizacionArchivoPsicotecnicoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RealizacionArchivoPsicotecnico::class);
    }

    /**
     * @return array<int, true>
     */
    public function idsPorUsuario(int $usuarioId): array
    {
        $filas = $this->createQueryBuilder('r')
            ->select('IDENTITY(r.archivo) AS archivoId')
            ->where('r.usuario = :usuario')
            ->setParameter('usuario', $usuarioId)
            ->getQuery()
            ->getScalarResult();

        $ids = [];
        foreach ($filas as $fila) {
            $ids[(int) $fila['archivoId']] = true;
        }

        return $ids;
    }

    /**
     * @param list<int> $archivoIds
     * @return list<RealizacionArchivoPsicotecnico>
     */
    public function findPorUsuarioYArchivos(User $usuario, array $archivoIds): array
    {
        if ($archivoIds === []) {
            return [];
        }

        return $this->createQueryBuilder('r')
            ->where('r.usuario = :usuario')
            ->andWhere('r.archivo IN (:archivos)')
            ->setParameter('usuario', $usuario)
            ->setParameter('archivos', $archivoIds)
            ->getQuery()
            ->getResult();
    }
}
