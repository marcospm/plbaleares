<?php

namespace App\Repository;

use App\Entity\Ley;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Cache\CacheItemPoolInterface;

/**
 * @extends ServiceEntityRepository<Ley>
 */
class LeyRepository extends ServiceEntityRepository
{
    private ?CacheItemPoolInterface $cache = null;

    public function __construct(ManagerRegistry $registry, ?CacheItemPoolInterface $cache = null)
    {
        parent::__construct($registry, Ley::class);
        $this->cache = $cache;
    }

    /**
     * Leyes ordenadas por nombre. La caché solo guarda los ids: una entidad
     * serializada pierde la conexión con la base y sus artículos cuentan como 0.
     *
     * @return list<Ley>
     */
    public function findAllOrderedByNombre(): array
    {
        return $this->leyesOrdenadas('leyes_ids_orden_nombre', null);
    }

    /**
     * @return list<Ley>
     */
    public function findActivasOrderedByNombre(): array
    {
        return $this->leyesOrdenadas('leyes_activas_ids_orden_nombre', true);
    }

    /**
     * @return array<int, int>
     */
    public function contarArticulos(): array
    {
        $filas = $this->getEntityManager()->createQuery(
            'SELECT IDENTITY(a.ley) AS id, COUNT(a.id) AS total FROM App\Entity\Articulo a GROUP BY a.ley'
        )->getArrayResult();

        $totales = [];
        foreach ($filas as $fila) {
            $totales[(int) $fila['id']] = (int) $fila['total'];
        }

        return $totales;
    }

    /**
     * Limpia el cache de leyes (llamar después de crear/editar/eliminar leyes)
     */
    public function clearCache(): void
    {
        if ($this->cache) {
            $this->cache->deleteItems([
                'leyes_all_ordered_nombre',
                'leyes_activas_ordered_nombre',
                'leyes_ids_orden_nombre',
                'leyes_activas_ids_orden_nombre',
            ]);
        }
    }

    /**
     * @return list<Ley>
     */
    private function leyesOrdenadas(string $cacheKey, ?bool $soloActivas): array
    {
        $ids = $this->idsEnCache($cacheKey);
        if ($ids === null) {
            $criterios = $soloActivas === null ? [] : ['activo' => true];
            $leyes = array_values($this->findBy($criterios, ['nombre' => 'ASC']));
            $ids = [];
            foreach ($leyes as $ley) {
                if ($ley->getId() !== null) {
                    $ids[] = $ley->getId();
                }
            }
            $this->guardarIds($cacheKey, $ids);

            return $leyes;
        }

        return $this->cargarEnOrden($ids);
    }

    /**
     * @return list<int>|null
     */
    private function idsEnCache(string $cacheKey): ?array
    {
        if ($this->cache === null) {
            return null;
        }

        $item = $this->cache->getItem($cacheKey);
        if (!$item->isHit()) {
            return null;
        }

        $ids = $item->get();
        if (!is_array($ids)) {
            return null;
        }

        $limpios = [];
        foreach ($ids as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $limpios[] = (int) $id;
            }
        }

        return $limpios;
    }

    /**
     * @param list<int> $ids
     */
    private function guardarIds(string $cacheKey, array $ids): void
    {
        if ($this->cache === null) {
            return;
        }

        $item = $this->cache->getItem($cacheKey);
        $item->set($ids);
        $item->expiresAfter(3600);
        $this->cache->save($item);
    }

    /**
     * @param list<int> $ids
     * @return list<Ley>
     */
    private function cargarEnOrden(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $porId = [];
        foreach ($this->findBy(['id' => $ids]) as $ley) {
            $porId[$ley->getId()] = $ley;
        }

        $ordenadas = [];
        foreach ($ids as $id) {
            if (isset($porId[$id])) {
                $ordenadas[] = $porId[$id];
            }
        }

        return $ordenadas;
    }

    /**
     * Encuentra leyes activas con formato de fecha en el nombre.
     * @param int[]|null $temaIds Si se indica, solo leyes de esos temas
     * @return Ley[]
     */
    public function findLeyesConFormatoFecha(?array $temaIds = null): array
    {
        $qb = $this->createQueryBuilder('l')
            ->where('l.activo = :activo')
            ->andWhere('l.nombre != :nombreLeyExcluida')
            ->setParameter('activo', true)
            ->setParameter('nombreLeyExcluida', 'Accidentes de Tráfico')
            ->orderBy('l.nombre', 'ASC');

        if ($temaIds !== null && $temaIds !== []) {
            $qb->innerJoin('l.temas', 't')
                ->andWhere('t.id IN (:temaIds)')
                ->setParameter('temaIds', $temaIds);
        }

        $leyes = $qb->getQuery()->getResult();

        $patron = '/\d+\/\d+,\s*de\s+\d+\s+de\s+\w+/i';

        return array_filter($leyes, function (Ley $ley) use ($patron) {
            $nombre = $ley->getNombre() ?? '';
            return preg_match($patron, $nombre) === 1;
        });
    }
}

