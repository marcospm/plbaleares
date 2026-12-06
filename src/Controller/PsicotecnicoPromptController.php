<?php

namespace App\Controller;

use App\Service\PromptExamenPsicotecnico;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class PsicotecnicoPromptController extends AbstractController
{
    #[Route('/psicotecnico/prompt-examen', name: 'app_psicotecnico_prompt_examen', methods: ['GET'])]
    public function index(Request $request, PromptExamenPsicotecnico $prompts): Response
    {
        $nivel = $request->query->getString('nivel', PromptExamenPsicotecnico::NIVEL_NORMAL);
        if (!$prompts->esNivel($nivel)) {
            $nivel = PromptExamenPsicotecnico::NIVEL_NORMAL;
        }

        $nivelTexto = trim($request->query->getString('nivel_texto'));
        $nivelLibre = null;
        $nivelPendiente = false;
        if ($nivel === PromptExamenPsicotecnico::NIVEL_OTRO) {
            if ($nivelTexto === '') {
                $nivelPendiente = true;
            } else {
                try {
                    $nivelLibre = $prompts->interpretarNivelLibre($nivelTexto);
                    $nivelTexto = $nivelLibre;
                } catch (\InvalidArgumentException $e) {
                    $nivelPendiente = true;
                    $this->addFlash('error', $e->getMessage());
                }
            }
        } else {
            $nivelTexto = '';
        }

        $seleccion = $request->query->get('formulario') === '1'
            ? $prompts->normalizar($request->query->all('areas'))
            : $prompts->normalizar(null);

        $preguntasTexto = trim($request->query->getString('preguntas'));
        $preguntas = null;
        $preguntasInvalidas = false;
        if ($preguntasTexto !== '') {
            try {
                $preguntas = $prompts->interpretarTotal($preguntasTexto);
            } catch (\InvalidArgumentException $e) {
                $preguntasInvalidas = true;
                $this->addFlash('error', $e->getMessage());
            }
        }

        $instruccionTexto = trim($request->query->getString('instruccion'));
        $instruccion = null;
        $instruccionInvalida = false;
        if ($instruccionTexto !== '') {
            try {
                $instruccion = $prompts->interpretarInstruccion($instruccionTexto);
                $instruccionTexto = $instruccion ?? '';
            } catch (\InvalidArgumentException $e) {
                $instruccionInvalida = true;
                $this->addFlash('error', $e->getMessage());
            }
        }

        $prompt = null;
        $plan = null;
        if ($seleccion === []) {
            $this->addFlash('error', 'Selecciona al menos un área.');
        } elseif (!$preguntasInvalidas && !$nivelPendiente && !$instruccionInvalida) {
            try {
                $plan = $prompts->planificar($seleccion, $preguntas);
                $prompt = $prompts->generar($nivel, $seleccion, $preguntas, $nivelLibre, $instruccion);
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->render('psicotecnico/prompt_examen.html.twig', [
            'nivel' => $nivel,
            'nivelTexto' => $nivelTexto,
            'nivelPendiente' => $nivelPendiente,
            'maximoNivel' => PromptExamenPsicotecnico::MAXIMO_NIVEL,
            'niveles' => $prompts->niveles(),
            'areas' => $prompts->areas(),
            'seleccion' => $seleccion,
            'prompt' => $prompt,
            'preguntasTexto' => $preguntasTexto,
            'instruccionTexto' => $instruccionTexto,
            'instruccionInvalida' => $instruccionInvalida,
            'maximoInstruccion' => PromptExamenPsicotecnico::MAXIMO_INSTRUCCION,
            'maximoPreguntas' => PromptExamenPsicotecnico::MAXIMO_PREGUNTAS,
            'personalizado' => $plan['personalizado'] ?? false,
            'reparto' => $plan['porArea'] ?? [],
            'total' => $plan['total'] ?? 0,
            'minutos' => $plan['minutos'] ?? 0,
        ]);
    }
}
