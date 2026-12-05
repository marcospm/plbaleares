<?php

namespace App\Controller;

use App\Entity\ExamenGratuito;
use App\Entity\TipoExamenGratuito;
use App\Repository\ExamenGratuitoRepository;
use App\Service\AlmacenExamenGratuito;
use App\Service\CalculoNota;
use App\Service\RankingExamenGratuito;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\SluggerInterface;

class ExamenGratuitoPublicoController extends AbstractController
{
    public function __construct(
        private readonly AlmacenExamenGratuito $almacen,
        private readonly SluggerInterface $slugger,
        private readonly RankingExamenGratuito $ranking,
    ) {
    }

    #[Route('/examenes-gratuitos', name: 'app_examen_gratuito_publico', methods: ['GET'])]
    #[Route('/examanes-gratuitos', name: 'app_examen_gratuito_publico_typo', methods: ['GET'])]
    public function index(Request $request, ExamenGratuitoRepository $examenGratuitoRepository, CalculoNota $calculoNota): Response
    {
        $examenes = $examenGratuitoRepository->findPublicados();
        $identidad = $this->ranking->identificar($request);
        $participante = $identidad['participante'];

        $response = $this->render('examen_gratuito/publico.html.twig', [
            'examenes' => $examenes,
            'grupos' => $this->agrupar($examenes),
            'alias' => $participante?->getAlias(),
            'sugerencia' => $participante === null && $examenes !== [] ? $this->ranking->sugerencia($request) : null,
            'rankings' => $this->ranking->vistas($examenes, $participante),
            'fallosExamen' => $calculoNota->fallosExamen(),
            'fallosPsicotecnico' => $calculoNota->fallosPsicotecnico(),
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);
        if ($identidad['cookieInvalida']) {
            $response->headers->clearCookie(RankingExamenGratuito::COOKIE, '/', null, $request->isSecure(), true, Cookie::SAMESITE_LAX);
        }

        return $response;
    }

    #[Route('/examenes-gratuitos/alias', name: 'app_examen_gratuito_alias', methods: ['POST'])]
    public function alias(Request $request): Response
    {
        $examenId = $this->idExamenEnviado($request);
        if (!$this->isCsrfTokenValid('ranking_alias', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'No hemos podido guardar el nombre. Recarga la página y vuelve a intentarlo.');

            return $this->volver($examenId);
        }

        $identidad = $this->ranking->identificar($request);
        if ($identidad['participante'] !== null) {
            $this->addFlash('info', 'En el ranking ya eres ' . $identidad['participante']->getAlias() . '.');

            return $this->volver($examenId);
        }

        if ($request->getPayload()->getString('accion') === 'otro') {
            $this->ranking->cambiarSugerencia($request);

            return $this->volver($examenId);
        }

        $resultado = $this->ranking->reclamar($request);
        if (!$resultado['ok']) {
            $this->addFlash('error', $resultado['error']);

            return $this->volver($examenId);
        }

        $this->addFlash('success', 'En el ranking eres ' . $resultado['alias'] . '. Acuérdate de este nombre: es el tuyo.');
        $response = $this->volver($examenId);
        $response->headers->setCookie(Cookie::create(
            RankingExamenGratuito::COOKIE,
            $resultado['token'],
            new \DateTimeImmutable('+400 days'),
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            Cookie::SAMESITE_LAX,
        ));

        return $response;
    }

    #[Route('/examenes-gratuitos/{id}/nota', name: 'app_examen_gratuito_nota', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function nota(Request $request, ExamenGratuito $examen): Response
    {
        if (!$examen->isActivo()) {
            $this->addFlash('error', 'Este examen no está disponible.');

            return $this->volver();
        }

        if (!$this->isCsrfTokenValid('ranking_nota', $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'No hemos podido publicar la nota. Recarga la página y vuelve a intentarlo.');

            return $this->volver($examen->getId());
        }

        $identidad = $this->ranking->identificar($request);
        if ($identidad['participante'] === null) {
            $this->addFlash('error', 'Primero acepta el nombre anónimo. Así podrás reconocerte en el ranking.');

            return $this->volver($examen->getId());
        }

        if ($request->getPayload()->getString('confirmar') !== '1') {
            $this->addFlash('error', 'Antes de publicar, confirma que la nota es la tuya y que no la has inventado.');

            return $this->volver($examen->getId());
        }

        $resultado = $this->ranking->publicar(
            $identidad['participante'],
            $examen,
            $request->getPayload()->get('aciertos'),
            $request->getPayload()->get('errores'),
        );
        if (!$resultado['ok']) {
            $this->addFlash('error', $resultado['error']);

            return $this->volver($examen->getId());
        }

        $notaTexto = number_format($resultado['nota'], 2, ',', '.');
        $verbo = $resultado['nueva'] ? 'Nota publicada' : 'Nota actualizada';
        if ($resultado['total'] <= 1) {
            $this->addFlash('success', $verbo . ': ' . $notaTexto . ' sobre 20. Eres la primera persona en este examen.');
        } else {
            $this->addFlash('success', sprintf(
                '%s: %s sobre 20. Vas en el puesto %d de %d.',
                $verbo,
                $notaTexto,
                $resultado['puesto'],
                $resultado['total'],
            ));
        }

        return $this->volver($examen->getId());
    }

    #[Route('/examenes-gratuitos/{id}/descargar', name: 'app_examen_gratuito_descargar', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function descargar(ExamenGratuito $examen, ExamenGratuitoRepository $examenGratuitoRepository): Response
    {
        if (!$examen->isActivo() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createNotFoundException('Este examen no está disponible.');
        }

        $nombreArchivo = $examen->getNombreArchivo();
        if ($nombreArchivo === null || $nombreArchivo === '') {
            throw $this->createNotFoundException('Este examen no tiene PDF.');
        }

        try {
            $ruta = $this->almacen->ruta($nombreArchivo);
        } catch (\RuntimeException) {
            throw $this->createNotFoundException('No se encontró el archivo PDF.');
        }

        $ascii = $this->slugger->slug($examen->getNombre() ?? 'examen')->lower()->toString();
        $ascii = trim($ascii, '-_.');
        if ($ascii === '') {
            $ascii = 'examen';
        }
        $visible = trim((string) preg_replace('/[\\\\\\/:*?"<>|\r\n]+/u', ' ', $examen->getNombre() ?? 'examen'));
        $visible = trim((string) preg_replace('/\s+/u', ' ', $visible));
        if ($visible === '') {
            $visible = $ascii;
        }

        if ($examen->isActivo() && !$this->isGranted('ROLE_ADMIN') && $examen->getId() !== null) {
            $examenGratuitoRepository->registrarDescarga($examen->getId());
        }

        $response = new BinaryFileResponse($ruta);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $visible . '.pdf', $ascii . '.pdf');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }

    private function volver(?int $examenId = null): Response
    {
        $url = $this->generateUrl('app_examen_gratuito_publico');
        if ($examenId !== null) {
            $url .= '#examen-' . $examenId;
        }

        return $this->redirect($url);
    }

    private function idExamenEnviado(Request $request): ?int
    {
        $valor = $request->getPayload()->get('examen');
        if (!is_scalar($valor) || !preg_match('/^\d{1,10}$/', (string) $valor)) {
            return null;
        }

        $id = (int) $valor;

        return $id > 0 ? $id : null;
    }

    /**
     * @param list<ExamenGratuito> $examenes
     * @return list<array{tipo: TipoExamenGratuito, examenes: list<ExamenGratuito>}>
     */
    private function agrupar(array $examenes): array
    {
        $porTipo = [];
        foreach (TipoExamenGratuito::cases() as $tipo) {
            $porTipo[$tipo->value] = [];
        }
        foreach ($examenes as $examen) {
            $porTipo[$examen->getTipo()->value][] = $examen;
        }

        $grupos = [];
        foreach (TipoExamenGratuito::cases() as $tipo) {
            if ($porTipo[$tipo->value] !== []) {
                $grupos[] = [
                    'tipo' => $tipo,
                    'examenes' => $porTipo[$tipo->value],
                ];
            }
        }

        return $grupos;
    }
}
