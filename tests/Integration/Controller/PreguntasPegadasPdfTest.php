<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Articulo;
use App\Entity\Municipio;
use App\Entity\TemaMunicipal;
use App\Tests\Integration\TestCase;
use Smalot\PdfParser\Parser;

class PreguntasPegadasPdfTest extends TestCase
{
    private const BLOQUE = <<<'TXT'
---
ARTICULO: 1
PREGUNTA: Según el artículo 1 de %s, ¿cuál es el plazo?
A: Diez días
B: Quince días
C: Veinte días
D: Treinta días
CORRECTA: C
EXPLICACION: El artículo fija veinte días.
---
TXT;

    public function testDescargaElPdfDeLasPreguntasGenerales(): void
    {
        $this->loginAsAdmin();
        $ley = $this->createTestLey();
        $tema = $this->createTestTema($ley, 'Tema pegado');
        $articulo = new Articulo();
        $articulo->setNumero(1);
        $articulo->setLey($ley);
        $articulo->setActivo(true);
        $this->entityManager->persist($articulo);
        $this->entityManager->flush();

        $this->comprobarDescarga('app_pregunta_procesar_pegar', [
            'tema' => $tema->getId(),
            'ley' => $ley->getId(),
        ], 'Ley de Prueba', 'preguntas_tema_pegado.pdf');
    }

    public function testDescargaElPdfDeLasPreguntasMunicipales(): void
    {
        $this->loginAsAdmin();
        $municipio = new Municipio();
        $municipio->setNombre('Municipio '.uniqid());
        $municipio->setActivo(true);
        $tema = new TemaMunicipal();
        $tema->setNombre('Tema municipal pegado');
        $tema->setActivo(true);
        $tema->setMunicipio($municipio);
        $this->entityManager->persist($municipio);
        $this->entityManager->persist($tema);
        $this->entityManager->flush();

        $this->comprobarDescarga('app_pregunta_municipal_procesar_pegar', [
            'municipio' => $municipio->getId(),
            'tema_municipal' => $tema->getId(),
        ], $tema->getNombre().' de '.$municipio->getNombre(), 'preguntas_tema_municipal_pegado.pdf');
    }

    /**
     * @param array<string, mixed> $datos
     */
    private function comprobarDescarga(string $ruta, array $datos, string $norma, string $archivo): void
    {
        $url = $this->client->getContainer()->get('router')->generate($ruta);
        $vista = $this->client->request('POST', $url, $datos + [
            'modo' => 'unico',
            'dificultad' => 'facil',
            'bloque' => sprintf(self::BLOQUE, $norma),
        ]);
        $this->assertResponseIsSuccessful();

        $boton = $vista->selectButton('Descargar PDF');
        self::assertCount(1, $boton);
        self::assertNull($boton->attr('formtarget'));
        $this->client->submit($boton->form());

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $this->assertResponseHeaderSame('Content-Disposition', 'attachment; filename='.$archivo);
        $pdf = (new Parser())->parseContent((string) $this->client->getResponse()->getContent());
        self::assertCount(3, $pdf->getPages());
        self::assertStringContainsString('Según el artículo 1 de', $pdf->getPages()[1]->getText());
        self::assertStringContainsString('El artículo fija veinte días.', $pdf->getPages()[2]->getText());
    }
}
