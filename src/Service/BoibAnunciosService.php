<?php

namespace App\Service;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Localiza en un boletín del BOIB los anuncios relacionados con la policía.
 *
 * No lee el PDF del sumario: la web del boletín publica los mismos anuncios, una
 * página por sección, con su organismo, número de registro, página (el número que
 * el sumario imprime a la derecha) y enlace al PDF de cada uno.
 *
 * La página depende del idioma: el mismo anuncio tiene una numeración en la edición
 * en castellano y otra en la catalana. Aquí se usa siempre la castellana, igual que
 * el enlace al sumario.
 */
class BoibAnunciosService
{
    private const BASE = 'https://www.caib.es';
    private const PATRON_POLICIA = '/polic[ií]a|subinspector|proceso\s+(?:selectivo\s+)?unificado/iu';
    private const SEGUNDOS_CACHE = 7 * 24 * 3600;

    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
    ) {
    }

    /**
     * @return array{total: int, anuncios: list<array<string, ?string>>}
     */
    public function anunciosDePolicia(int $ano, int $id): array
    {
        // Un boletín publicado no cambia: basta con descargarlo una vez.
        $todos = $this->cache->get(
            sprintf('boib_anuncios_v1_%d_%d', $ano, $id),
            function (ItemInterface $item) use ($ano, $id): array {
                $item->expiresAfter(self::SEGUNDOS_CACHE);

                return $this->descargarAnuncios($ano, $id);
            }
        );

        return [
            'total' => count($todos),
            'anuncios' => array_values(array_filter($todos, $this->esDePolicia(...))),
        ];
    }

    /** @param array<string, ?string> $anuncio */
    public function esDePolicia(array $anuncio): bool
    {
        return preg_match(self::PATRON_POLICIA, (string) $anuncio['titulo']) === 1;
    }

    /**
     * Extrae los anuncios de la página de una sección, en el orden del sumario.
     *
     * @return list<array<string, ?string>>
     */
    public function extraerAnuncios(string $html): array
    {
        $pagina = $this->crawler($html);
        $seccion = $this->texto($pagina->filter('.portada > h2'));
        $anuncios = [];

        $pagina->filter('ul.resolucions > li')->each(function (Crawler $li) use (&$anuncios, $seccion): void {
            // Las secciones sin subsecciones intercalan <li> vacíos.
            $registro = $this->texto($li->children('p.registre'));
            if ($registro === null) {
                return;
            }

            // «Número de registro» o «Número de edicto», según la sección.
            preg_match('/Número\s+de\s+\p{L}+\s+(\d+)/iu', $registro, $numero);
            preg_match('/Páginas?\s+(\d+(?:\s*-\s*\d+)?)/iu', $registro, $paginas);

            // El organismo superior va suelto en el h3 y el que publica, en <strong>.
            $organismos = $li->closest('div.caja')
                ?->filterXPath('.//h3[contains(@class, "organisme")]//text()[normalize-space()]')
                ->each(fn (Crawler $n) => $this->limpiar($n->text())) ?? [];

            $subseccion = $li->closest('ul.entitats')?->previousAll()->filter('h3');

            $anuncios[] = [
                'titulo' => $this->texto($li->children('p')) ?? '',
                'seccion' => $seccion,
                'subseccion' => $subseccion !== null ? $this->texto($subseccion) : null,
                'organismo' => implode(' · ', $organismos) ?: null,
                'registro' => $numero[1] ?? null,
                'pagina' => isset($paginas[1]) ? preg_replace('/\s+/', '', $paginas[1]) : null,
                'urlPdf' => $this->enlace($li->filter('a[href*="/eboibfront/pdf/"]')),
                'urlHtml' => $this->enlace($li->filter('a[rel="bookmark"]')),
            ];
        });

        return $anuncios;
    }

    /** @return list<array<string, ?string>> */
    private function descargarAnuncios(int $ano, int $id): array
    {
        $portada = $this->pedir(sprintf('%s/eboibfront/es/%d/%d', self::BASE, $ano, $id))->getContent();

        $urls = array_unique(array_filter(
            $this->crawler($portada)->filter('a[rel="section"]')->each(fn (Crawler $a) => $this->enlace($a))
        ));

        // Se lanzan todas las peticiones antes de leer ninguna, para que vayan en paralelo.
        $respuestas = array_map($this->pedir(...), $urls);
        $paginas = $respuestas === []
            ? [$portada]
            : array_map(static fn ($respuesta) => $respuesta->getContent(), $respuestas);

        $anuncios = array_merge(...array_values(array_map($this->extraerAnuncios(...), $paginas)));

        // Si la CAIB cambia su web, mejor un error que decir que no hay anuncios.
        if ($anuncios === []) {
            throw new \RuntimeException('No se ha podido leer ningún anuncio de este boletín en la web del BOIB.');
        }

        return $anuncios;
    }

    private function pedir(string $url): ResponseInterface
    {
        return $this->httpClient->request('GET', $url, [
            'timeout' => 20,
            'headers' => ['User-Agent' => 'Mozilla/5.0', 'Accept' => 'text/html'],
        ]);
    }

    private function crawler(string $html): Crawler
    {
        $crawler = new Crawler();
        $crawler->addHtmlContent($html, 'UTF-8');

        return $crawler;
    }

    /** Solo se aceptan enlaces a la propia CAIB. */
    private function enlace(Crawler $a): ?string
    {
        $href = $a->count() > 0 ? trim((string) $a->first()->attr('href')) : '';
        if (str_starts_with($href, '/') && !str_starts_with($href, '//')) {
            $href = self::BASE . $href;
        }

        return str_starts_with($href, self::BASE . '/') ? $href : null;
    }

    private function texto(Crawler $nodo): ?string
    {
        return $nodo->count() > 0 ? $this->limpiar($nodo->first()->text()) : null;
    }

    private function limpiar(string $texto): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $texto));
    }
}
