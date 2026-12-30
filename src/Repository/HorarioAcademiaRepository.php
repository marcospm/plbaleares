<?php

namespace App\Repository;

use App\Entity\HorarioAcademia;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<HorarioAcademia>
 */
class HorarioAcademiaRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, HorarioAcademia::class);
    }

    /**
     * @return list<HorarioAcademia>
     */
    public function findOrdenados(): array
    {
        return $this->createQueryBuilder('h')
            ->orderBy('h.anio', 'DESC')
            ->addOrderBy('h.mes', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findPorMes(int $mes, int $anio): ?HorarioAcademia
    {
        return $this->findOneBy(['mes' => $mes, 'anio' => $anio]);
    }

    public function findParaAlumno(?int $mes = null, ?int $anio = null): ?HorarioAcademia
    {
        if ($mes !== null && $anio !== null) {
            $elegido = $this->findPorMes($mes, $anio);
            if ($elegido instanceof HorarioAcademia) {
                return $elegido;
            }
        }

        $hoy = new \DateTimeImmutable('today');
        $actual = $this->findPorMes((int) $hoy->format('n'), (int) $hoy->format('Y'));
        if ($actual instanceof HorarioAcademia) {
            return $actual;
        }

        $ordenados = $this->findOrdenados();

        return $ordenados[0] ?? null;
    }
}
