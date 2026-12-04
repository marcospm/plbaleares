<?php

namespace App\Service;

use App\Entity\EjercicioPsicotecnico;
use App\Entity\ExamenSemanal;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Datos de la vista imprimible de un examen semanal, con la maqueta BISPOL.
 */
final class ExamenSemanalImpresion
{
    public function __construct(
        private ExamenSemanalPreguntasService $preguntas,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{examenSemanal: ExamenSemanal, items: list<array<string, mixed>>, mostrarRespuestas: bool, nombreArchivo: string, subtitulo: string}|null
     */
    public function parametros(ExamenSemanal $examen, bool $mostrarRespuestas): ?array
    {
        $items = $examen->isPsicotecnico()
            ? $this->ejercicios($examen)
            : $this->preguntasDe($examen);

        if ($items === []) {
            return null;
        }

        $prefijo = $mostrarRespuestas ? 'respuestas_' : 'examen_';
        $nombre = preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $examen->getNombre())) ?: 'semanal';

        return [
            'examenSemanal' => $examen,
            'items' => $items,
            'mostrarRespuestas' => $mostrarRespuestas,
            'nombreArchivo' => $prefijo.$nombre,
            'subtitulo' => $this->subtitulo($examen),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function preguntasDe(ExamenSemanal $examen): array
    {
        $items = [];
        $numero = 1;
        foreach ($this->preguntas->paraExamen($examen) as $pregunta) {
            $items[] = [
                'numero' => $numero,
                'texto' => (string) $pregunta->getTexto(),
                'figura' => null,
                'opciones' => [
                    'A' => (string) $pregunta->getOpcionA(),
                    'B' => (string) $pregunta->getOpcionB(),
                    'C' => (string) $pregunta->getOpcionC(),
                    'D' => (string) $pregunta->getOpcionD(),
                ],
                'correcta' => (string) $pregunta->getRespuestaCorrecta(),
                'solucion' => $pregunta->getRetroalimentacion(),
            ];
            ++$numero;
        }

        return $items;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ejercicios(ExamenSemanal $examen): array
    {
        $ids = $examen->getEjerciciosIds();
        if ($ids === []) {
            return [];
        }

        $porId = [];
        $encontrados = $this->entityManager->createQueryBuilder()
            ->select('e')
            ->from(EjercicioPsicotecnico::class, 'e')
            ->leftJoin('e.dificultad', 'd')
            ->addSelect('d')
            ->where('e.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
        foreach ($encontrados as $ejercicio) {
            $id = $ejercicio->getId();
            if ($id !== null) {
                $porId[$id] = $ejercicio;
            }
        }

        $items = [];
        $numero = 1;
        foreach ($ids as $id) {
            if (!isset($porId[$id])) {
                continue;
            }
            $ejercicio = $porId[$id];
            $items[] = [
                'numero' => $numero,
                'texto' => (string) $ejercicio->getEnunciado(),
                'figura' => $ejercicio->getFigura(),
                'opciones' => [
                    'A' => (string) $ejercicio->getOpcionA(),
                    'B' => (string) $ejercicio->getOpcionB(),
                    'C' => (string) $ejercicio->getOpcionC(),
                    'D' => (string) $ejercicio->getOpcionD(),
                ],
                'correcta' => (string) $ejercicio->getRespuestaCorrecta(),
                'solucion' => $ejercicio->getSolucion(),
            ];
            ++$numero;
        }

        return $items;
    }

    private function subtitulo(ExamenSemanal $examen): string
    {
        if ($examen->isPsicotecnico()) {
            return 'Psicotécnico';
        }
        if ($examen->getMunicipio() !== null) {
            return (string) $examen->getMunicipio()->getNombre();
        }
        if ($examen->getConvocatoria() !== null) {
            return (string) $examen->getConvocatoria()->getNombre();
        }

        return 'Illes Balears';
    }
}
