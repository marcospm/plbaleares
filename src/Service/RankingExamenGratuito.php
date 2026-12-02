<?php

namespace App\Service;

use App\Entity\ExamenGratuito;
use App\Entity\NotaExamenGratuito;
use App\Entity\ParticipanteRanking;
use App\Repository\NotaExamenGratuitoRepository;
use App\Repository\ParticipanteRankingRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

final class RankingExamenGratuito
{
    public const COOKIE = 'bispol_ranking';
    public const SESION_ALIAS = 'examen_gratuito_alias';

    public function __construct(
        private readonly ParticipanteRankingRepository $participantes,
        private readonly NotaExamenGratuitoRepository $notas,
        private readonly AliasAnonimo $aliasAnonimo,
        private readonly CalculadoraNotaGratuita $calculadora,
        private readonly ResumenRanking $resumen,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return array{participante: ?ParticipanteRanking, cookieInvalida: bool}
     */
    public function identificar(Request $request): array
    {
        $token = $request->cookies->get(self::COOKIE);
        if (!is_string($token) || preg_match('/^[a-f0-9]{64}$/', $token) !== 1) {
            return [
                'participante' => null,
                'cookieInvalida' => is_string($token) && $token !== '',
            ];
        }

        $participante = $this->participantes->findOneByTokenHash(hash('sha256', $token));

        return [
            'participante' => $participante,
            'cookieInvalida' => $participante === null,
        ];
    }

    public function sugerencia(Request $request): string
    {
        $actual = $request->getSession()->get(self::SESION_ALIAS);
        if (is_string($actual) && $this->aliasAnonimo->esValido($actual) && !$this->participantes->aliasExiste($actual)) {
            return $actual;
        }

        $nuevo = $this->proponer(null);
        $request->getSession()->set(self::SESION_ALIAS, $nuevo);

        return $nuevo;
    }

    public function cambiarSugerencia(Request $request): string
    {
        $actual = $request->getSession()->get(self::SESION_ALIAS);
        $nuevo = $this->proponer(is_string($actual) ? $actual : null);
        $request->getSession()->set(self::SESION_ALIAS, $nuevo);

        return $nuevo;
    }

    /**
     * @return array{ok: true, token: string, alias: string}|array{ok: false, error: string}
     */
    public function reclamar(Request $request): array
    {
        $alias = $request->getSession()->get(self::SESION_ALIAS);
        if (!is_string($alias) || !$this->aliasAnonimo->esValido($alias)) {
            $this->sugerencia($request);

            return ['ok' => false, 'error' => 'Elige uno de los nombres que te propone la página.'];
        }

        if ($this->participantes->aliasExiste($alias)) {
            $request->getSession()->remove(self::SESION_ALIAS);

            return ['ok' => false, 'error' => 'Ese nombre acaba de usarse. Te proponemos otro.'];
        }

        $token = bin2hex(random_bytes(32));
        $participante = new ParticipanteRanking();
        $participante->setAlias($alias);
        $participante->setTokenHash(hash('sha256', $token));
        $participante->setCreadoEn(new \DateTime());

        try {
            $this->em->persist($participante);
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            $request->getSession()->remove(self::SESION_ALIAS);

            return ['ok' => false, 'error' => 'Ese nombre acaba de usarse. Te proponemos otro.'];
        }

        $request->getSession()->remove(self::SESION_ALIAS);

        return ['ok' => true, 'token' => $token, 'alias' => $alias];
    }

    /**
     * @return array{ok: true, nota: float, puesto: int, total: int, nueva: bool}|array{ok: false, error: string}
     */
    public function publicar(ParticipanteRanking $participante, ExamenGratuito $examen, mixed $aciertos, mixed $errores): array
    {
        $calculo = $this->calculadora->calcular($examen->getTipo(), $aciertos, $errores);
        if (!$calculo['ok']) {
            return $calculo;
        }

        $nota = $this->notas->findUna($participante, $examen);
        $nueva = $nota === null;
        $ahora = new \DateTime();
        if ($nota === null) {
            $nota = new NotaExamenGratuito();
            $nota->setParticipante($participante);
            $nota->setExamen($examen);
            $nota->setPublicadaEn($ahora);
            $this->em->persist($nota);
        }

        $nota->setAciertos($calculo['aciertos']);
        $nota->setErrores($calculo['errores']);
        $nota->setTotalPreguntas($calculo['total']);
        $nota->setNota($calculo['nota']);
        $nota->setActualizadaEn($ahora);
        $this->em->flush();

        $vista = $this->vistaDe($examen, $participante);

        return [
            'ok' => true,
            'nota' => $calculo['nota'],
            'puesto' => $vista['puesto'] ?? 1,
            'total' => $vista['total'],
            'nueva' => $nueva,
        ];
    }

    /**
     * @param list<ExamenGratuito> $examenes
     * @return array<int, array{filas: list<array{puesto: int, alias: string, nota: float, mia: bool}>, total: int, media: ?float, puesto: ?int, porEncima: ?int, mia: ?array{aciertos: int, errores: int, total: int, nota: float}}>
     */
    public function vistas(array $examenes, ?ParticipanteRanking $yo): array
    {
        $ids = [];
        foreach ($examenes as $examen) {
            if ($examen->getId() !== null) {
                $ids[] = $examen->getId();
            }
        }

        $porExamen = [];
        $detalle = [];
        foreach ($ids as $id) {
            $porExamen[$id] = [];
            $detalle[$id] = null;
        }

        foreach ($this->notas->findPublicadasEn($ids) as $nota) {
            $examenId = $nota->getExamen()?->getId();
            $participante = $nota->getParticipante();
            if ($examenId === null || !isset($porExamen[$examenId]) || $participante === null) {
                continue;
            }

            $mia = $yo !== null && $participante->getId() === $yo->getId();
            $porExamen[$examenId][] = [
                'alias' => (string) $participante->getAlias(),
                'nota' => $nota->getNota(),
                'mia' => $mia,
            ];
            if ($mia) {
                $detalle[$examenId] = [
                    'aciertos' => $nota->getAciertos(),
                    'errores' => $nota->getErrores(),
                    'total' => $nota->getTotalPreguntas(),
                    'nota' => $nota->getNota(),
                ];
            }
        }

        $salida = [];
        foreach ($porExamen as $id => $filas) {
            $resumido = $this->resumen->resumir($filas);
            $resumido['mia'] = $detalle[$id];
            $salida[$id] = $resumido;
        }

        return $salida;
    }

    /**
     * @return array{filas: list<array{puesto: int, alias: string, nota: float, mia: bool}>, total: int, media: ?float, puesto: ?int, porEncima: ?int}
     */
    private function vistaDe(ExamenGratuito $examen, ParticipanteRanking $yo): array
    {
        $id = $examen->getId();
        if ($id === null) {
            return $this->resumen->resumir([]);
        }

        $filas = [];
        foreach ($this->notas->findPublicadasEn([$id]) as $nota) {
            $participante = $nota->getParticipante();
            if ($participante === null) {
                continue;
            }
            $filas[] = [
                'alias' => (string) $participante->getAlias(),
                'nota' => $nota->getNota(),
                'mia' => $participante->getId() === $yo->getId(),
            ];
        }

        return $this->resumen->resumir($filas);
    }

    private function proponer(?string $evitar): string
    {
        for ($intento = 0; $intento < 4; $intento++) {
            $alias = $this->aliasAnonimo->sugerir(function (array $candidatos) use ($evitar): array {
                $ocupados = $this->participantes->aliasesOcupados($candidatos);
                if ($evitar !== null && in_array($evitar, $candidatos, true) && !in_array($evitar, $ocupados, true)) {
                    $ocupados[] = $evitar;
                }

                return $ocupados;
            });
            if ($alias !== $evitar) {
                return $alias;
            }
        }

        return $this->aliasAnonimo->sugerir(fn (array $candidatos): array => $this->participantes->aliasesOcupados($candidatos));
    }
}
