<?php

namespace App\Tests\Unit;

use App\Service\BoibAnunciosService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class BoibAnunciosServiceTest extends TestCase
{
    private const PORTADA = '<ul><li><a rel="section" href="/eboibfront/es/2026/12375/seccion-ii/473">II</a></li>'
        . '<li><a rel="section" href="/eboibfront/es/2026/12375/seccion-iii/472">III</a></li></ul>';

    /** Marcado de las secciones con subsecciones. */
    private const SECCION_II = <<<'HTML'
        <div class="portada"><h2>Sección II. Autoridades y personal</h2><ul class="llistat"><li>
          <h3>Subsección segunda. Oposiciones y concursos</h3>
          <ul class="entitats">
            <li><div class="caja">
              <h3 class="organisme">ADMINISTRACIÓN DE LA COMUNIDAD AUTÓNOMA<strong>ESCUELA BALEAR</strong></h3>
              <ul class="resolucions"><li>
                <p>Plazas del proceso unificado de policía local, subinspector y policía</p>
                <p class="registre">Número de registro 12856 -
                  Páginas&nbsp;74065-74069</p>
                <a class="pdf" href='/eboibfront/pdf/es/2026/161/1235591'>PDF</a>
                <a class="html" rel="bookmark" href="https://www.caib.es/eboibfront/es/2026/12375/723534/resolucion">HTML</a>
              </li></ul>
            </div></li>
            <li><div class="caja">
              <h3 class="organisme"><strong>AYUNTAMIENTO DE MANACOR</strong></h3>
              <ul class="resolucions"><li>
                <p>Convocatoria de cuatro plazas de técnico</p>
                <p class="registre">Número de registro 12000 - Página&nbsp;74193</p>
              </li></ul>
            </div></li>
          </ul>
        </li></ul></div>
        HTML;

    /** Marcado de las secciones sin subsecciones: edicto, enlaces sin clase y un <li> vacío. */
    private const SECCION_III = <<<'HTML'
        <div class="portada"><h2>Sección III. Otras disposiciones</h2><ul class="llistat"><li>
          <ul class="entitats"><li><div class="caja">
            <h3 class="organisme"><strong>AYUNTAMIENTO DE PALMA</strong></h3>
            <ul class="resolucions"><li>
              <p>Puestos de la Policia Local de Palma</p>
              <p class="registre">Número de edicto 12770 - Página&nbsp;74660</p>
              <a href="/eboibfront/pdf/es/2026/161/1235420">PDF</a>
              <a rel="bookmark" href="https://otro-sitio.example/723448">HTML</a>
            </li><li></li></ul>
          </div></li></ul>
        </li></ul></div>
        HTML;

    public function testCadaAnuncioSaleUnaSolaVezConSuSitioEnElSumario(): void
    {
        $resultado = $this->servicio($this->respuestas())->anunciosDePolicia(2026, 12375);

        $this->assertSame(3, $resultado['total']);
        $this->assertSame([
            [
                'titulo' => 'Plazas del proceso unificado de policía local, subinspector y policía',
                'seccion' => 'Sección II. Autoridades y personal',
                'subseccion' => 'Subsección segunda. Oposiciones y concursos',
                'organismo' => 'ADMINISTRACIÓN DE LA COMUNIDAD AUTÓNOMA · ESCUELA BALEAR',
                'registro' => '12856',
                'pagina' => '74065-74069',
                'urlPdf' => 'https://www.caib.es/eboibfront/pdf/es/2026/161/1235591',
                'urlHtml' => 'https://www.caib.es/eboibfront/es/2026/12375/723534/resolucion',
            ],
            [
                'titulo' => 'Puestos de la Policia Local de Palma',
                'seccion' => 'Sección III. Otras disposiciones',
                'subseccion' => null,
                'organismo' => 'AYUNTAMIENTO DE PALMA',
                'registro' => '12770',
                'pagina' => '74660',
                'urlPdf' => 'https://www.caib.es/eboibfront/pdf/es/2026/161/1235420',
                'urlHtml' => null,
            ],
        ], $resultado['anuncios']);
    }

    public function testUnBoletinYaConsultadoNoSeVuelveADescargar(): void
    {
        $cliente = new MockHttpClient($this->respuestas());
        $servicio = new BoibAnunciosService($cliente, new ArrayAdapter());

        $servicio->anunciosDePolicia(2026, 12375);
        $servicio->anunciosDePolicia(2026, 12375);

        $this->assertSame(3, $cliente->getRequestsCount());
    }

    public function testSiNoSeReconoceLaPaginaAvisaEnVezDeDecirQueNoHayAnuncios(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->servicio([new MockResponse('<p>Mantenimiento</p>')])->anunciosDePolicia(2026, 12375);
    }

    /** @return list<MockResponse> */
    private function respuestas(): array
    {
        return [
            new MockResponse(self::PORTADA),
            new MockResponse(self::SECCION_II),
            new MockResponse(self::SECCION_III),
        ];
    }

    /** @param list<MockResponse> $respuestas */
    private function servicio(array $respuestas): BoibAnunciosService
    {
        return new BoibAnunciosService(new MockHttpClient($respuestas), new ArrayAdapter());
    }
}
