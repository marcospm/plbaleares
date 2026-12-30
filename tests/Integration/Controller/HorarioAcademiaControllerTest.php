<?php

namespace App\Tests\Integration\Controller;

use App\Entity\HorarioAcademia;
use App\Service\HorarioAcademiaAlmacen;
use App\Tests\Integration\TestCase;

class HorarioAcademiaControllerTest extends TestCase
{
    private string $pdfTemporal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limpiarHorarios();
        $this->pdfTemporal = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'horario-academia-test-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($this->pdfTemporal, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    }

    protected function tearDown(): void
    {
        if (isset($this->entityManager) && $this->entityManager->isOpen()) {
            $this->limpiarHorarios();
        }
        if (isset($this->pdfTemporal) && is_file($this->pdfTemporal)) {
            unlink($this->pdfTemporal);
        }

        parent::tearDown();
    }

    public function testAdminIndexRequiresAdmin(): void
    {
        $this->client->request('GET', '/admin/horario-academia/');
        $this->assertResponseRedirects('/login');

        $alumno = $this->createTestUser('alumnohorario', 'alumnohorario@test.com');
        $this->loginAsUser($alumno);
        $this->client->request('GET', '/admin/horario-academia/');
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminPuedeSubirSustituirYEliminarElHorario(): void
    {
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', '/admin/horario-academia/');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Horario de la academia');

        $form = $crawler->selectButton('Guardar horario')->form([
            'horario_academia[mes]' => '12',
            'horario_academia[anio]' => '2026',
            'horario_academia[archivo]' => $this->pdfTemporal,
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/horario-academia/');
        $this->client->followRedirect();
        $this->assertSelectorTextContains('body', 'Diciembre 2026');

        $horario = $this->entityManager->getRepository(HorarioAcademia::class)->findOneBy(['mes' => 12, 'anio' => 2026]);
        $this->assertInstanceOf(HorarioAcademia::class, $horario);
        $rutaPrimera = $this->almacen()->rutaAbsoluta($horario->getRutaArchivo());
        $this->assertNotNull($rutaPrimera);

        $crawler = $this->client->request('GET', '/admin/horario-academia/');
        $form = $crawler->selectButton('Guardar horario')->form([
            'horario_academia[mes]' => '12',
            'horario_academia[anio]' => '2026',
            'horario_academia[archivo]' => $this->pdfTemporal,
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/horario-academia/');

        $this->entityManager->clear();
        $sustituido = $this->entityManager->getRepository(HorarioAcademia::class)->findOneBy(['mes' => 12, 'anio' => 2026]);
        $this->assertInstanceOf(HorarioAcademia::class, $sustituido);
        $this->assertSame($horario->getId(), $sustituido->getId());
        $this->assertFileDoesNotExist($rutaPrimera);

        $this->client->request('GET', '/admin/horario-academia/' . $sustituido->getId() . '/pdf');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/pdf');

        $crawler = $this->client->request('GET', '/admin/horario-academia/');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/horario-academia/' . $sustituido->getId() . '/eliminar', [
            '_token' => $token,
        ]);
        $this->assertResponseRedirects('/admin/horario-academia/');

        $this->entityManager->clear();
        $this->assertNull($this->entityManager->getRepository(HorarioAcademia::class)->find($sustituido->getId()));
    }

    public function testAlumnoVeElHorarioEnPlanificacion(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', '/admin/horario-academia/');
        $form = $crawler->selectButton('Guardar horario')->form([
            'horario_academia[mes]' => (string) (int) date('n'),
            'horario_academia[anio]' => date('Y'),
            'horario_academia[archivo]' => $this->pdfTemporal,
        ]);
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/horario-academia/');

        $horario = $this->entityManager->getRepository(HorarioAcademia::class)->findOneBy([
            'mes' => (int) date('n'),
            'anio' => (int) date('Y'),
        ]);
        $this->assertInstanceOf(HorarioAcademia::class, $horario);

        $alumno = $this->createTestUser('alumnohorario2', 'alumnohorario2@test.com');
        $this->loginAsUser($alumno);

        $this->client->request('GET', '/mi-planificacion/');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Horario de la academia');
        $this->assertSelectorExists('iframe[title*="Horario de la academia"]');
        $this->assertSelectorTextContains('body', 'Mi planificación');

        $this->client->request('GET', '/mi-planificacion/horario-academia/' . $horario->getId());
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('content-type', 'application/pdf');
    }

    public function testAlumnoVePlanificacionAunqueNoHayaHorario(): void
    {
        $alumno = $this->createTestUser('alumnohorario3', 'alumnohorario3@test.com');
        $this->loginAsUser($alumno);

        $this->client->request('GET', '/mi-planificacion/');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'Horario de la academia');
        $this->assertSelectorTextContains('body', 'Todavía no hay un horario de la academia publicado');
    }

    private function almacen(): HorarioAcademiaAlmacen
    {
        return $this->client->getContainer()->get(HorarioAcademiaAlmacen::class);
    }

    private function limpiarHorarios(): void
    {
        $almacen = $this->client->getContainer()->get(HorarioAcademiaAlmacen::class);
        $horarios = $this->entityManager->getRepository(HorarioAcademia::class)->findAll();
        foreach ($horarios as $horario) {
            $almacen->borrar($horario);
            $this->entityManager->remove($horario);
        }
        $this->entityManager->flush();
        $this->entityManager->clear();
    }
}
