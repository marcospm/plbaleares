<?php

namespace App\Repository;

use App\Entity\ExamenGratuito;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExamenGratuito>
 */
class ExamenGratuitoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ExamenGratuito::class);
    }

    /**
     * @return list<ExamenGratuito>
     */
    public function findPublicados(): array
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.activo = true')
            ->orderBy('e.fechaSubida', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<ExamenGratuito>
     */
    public function findParaAdmin(): array
    {
        return $this->createQueryBuilder('e')
            ->orderBy('e.fechaSubida', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function registrarDescarga(int $id): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'UPDATE examen_gratuito SET descargas = descargas + 1, ultima_descarga = :ahora WHERE id = :id',
            [
                'ahora' => (new \DateTime())->format('Y-m-d H:i:s'),
                'id' => $id,
            ]
        );
    }
}
