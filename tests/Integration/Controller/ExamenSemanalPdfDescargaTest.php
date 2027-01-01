<?php

namespace App\Tests\Integration\Controller;

use App\Entity\Articulo;
use App\Entity\ExamenSemanal;
use App\Tests\Integration\TestCase;

class ExamenSemanalPdfDescargaTest extends TestCase
{
    public function testElAdminDescargaExamenYRespuestas(): void
    {
        $examen = $this->examenCerradoConPregunta();
        $this->loginAsAdmin();

        $this->comprobarDescarga('/examen-semanal/'.$examen->getId().'/pdf', 'examen_semanal_pdf.pdf');
        $this->comprobarDescarga('/examen-semanal/'.$examen->getId().'/pdf-respuestas', 'respuestas_semanal_pdf.pdf');
    }

    public function testElAlumnoDescargaExamenYSoluciones(): void
    {
        $examen = $this->examenCerradoConPregunta();
        $this->loginAsUser($this->createTestUser('alumno_pdf', 'alumno_pdf@test.com'));

        $base = $this->client->getContainer()->get('router');
        $this->comprobarDescarga($base->generate('app_examen_semanal_alumno_pdf', ['id' => $examen->getId()]), 'examen_semanal_pdf.pdf');
        $this->comprobarDescarga($base->generate('app_examen_semanal_alumno_respuestas', ['id' => $examen->getId()]), 'respuestas_semanal_pdf.pdf');
    }

    private function comprobarDescarga(string $url, string $archivo): void
    {
        $this->client->request('GET', $url);

        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/pdf');
        $this->assertResponseHeaderSame('Content-Disposition', 'attachment; filename='.$archivo);
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());
    }

    private function examenCerradoConPregunta(): ExamenSemanal
    {
        $ley = $this->createTestLey();
        $tema = $this->createTestTema($ley);
        $articulo = new Articulo();
        $articulo->setNumero(1);
        $articulo->setLey($ley);
        $articulo->setActivo(true);
        $this->entityManager->persist($articulo);

        $examen = $this->createTestExamenSemanal(
            $this->createTestUser('profesor', 'profesor@test.com', 'password123', ['ROLE_USER', 'ROLE_PROFESOR']),
            'Semanal PDF'
        );
        $examen->setModoCreacion('preguntas_especificas');
        $examen->setFechaApertura(new \DateTime('-7 days'));
        $examen->setFechaCierre(new \DateTime('-1 day'));
        $examen->addPregunta($this->createTestPregunta($tema, $ley, $articulo));
        $this->entityManager->flush();

        return $examen;
    }
}
