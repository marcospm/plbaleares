<?php

namespace App\Repository;

use App\Entity\EjercicioPsicotecnico;
use App\Entity\ExamenPsicotecnico;
use App\Entity\User;
use App\Service\CorreccionExamenPsicotecnico;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ExamenPsicotecnico>
 */
class ExamenPsicotecnicoRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
        private CorreccionExamenPsicotecnico $correccion,
    ) {
        parent::__construct($registry, ExamenPsicotecnico::class);
    }

    /**
     * @return list<ExamenPsicotecnico>
     */
    public function findByUsuario(User $usuario): array
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.usuario = :usuario')
            ->setParameter('usuario', $usuario)
            ->orderBy('e.fecha', 'DESC')
            ->addOrderBy('e.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Ejercicios cuya última respuesta del alumno, sin contar los blancos, es incorrecta.
     *
     * @return list<int>
     */
    public function idsFallados(User $usuario): array
    {
        $examenes = $this->createQueryBuilder('e')
            ->select('e.respuestas')
            ->andWhere('e.usuario = :usuario')
            ->setParameter('usuario', $usuario)
            ->orderBy('e.fecha', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        $respuestas = [];
        foreach ($examenes as $examen) {
            $respuestas[] = is_array($examen['respuestas'] ?? null) ? $examen['respuestas'] : [];
        }

        $ultimaRespuesta = [];
        foreach ($respuestas as $bloque) {
            foreach ($bloque as $id => $respuesta) {
                $letra = strtoupper(trim((string) $respuesta));
                if (in_array($letra, ['A', 'B', 'C', 'D'], true)) {
                    $ultimaRespuesta[(int) $id] = $letra;
                }
            }
        }
        if ($ultimaRespuesta === []) {
            return [];
        }

        $correctas = [];
        $filas = $this->getEntityManager()->createQueryBuilder()
            ->select('e.id AS id', 'e.respuestaCorrecta AS respuestaCorrecta')
            ->from(EjercicioPsicotecnico::class, 'e')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', array_keys($ultimaRespuesta))
            ->getQuery()
            ->getArrayResult();
        foreach ($filas as $fila) {
            $correctas[(int) $fila['id']] = (string) $fila['respuestaCorrecta'];
        }

        return $this->correccion->idsFallados($respuestas, $correctas);
    }
}
