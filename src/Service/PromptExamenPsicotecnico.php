<?php

namespace App\Service;

/**
 * Prompt del simulacro aptitudinal. El texto de maquetación es el que ya
 * genera el PDF con la imagen de Bispol. El nivel cambia la dificultad y
 * las áreas elegidas cambian el alcance: una, varias o las seis.
 *
 * Sin un total pedido, cada área lleva 14 preguntas (el simulacro). Si se
 * indica un total, ese número sustituye al reparto y se divide a partes
 * iguales entre las áreas elegidas.
 */
final class PromptExamenPsicotecnico
{
    public const NIVEL_NORMAL = 'normal';
    public const NIVEL_ALTO = 'alto';
    public const NIVEL_OTRO = 'otro';
    public const MAXIMO_PREGUNTAS = 200;
    public const MAXIMO_NIVEL = 120;
    public const MAXIMO_INSTRUCCION = 1000;

    private const PREGUNTAS_POR_AREA = 14;
    private const MINUTOS_POR_AREA = 10;

    /**
     * @return array<string, string>
     */
    public function niveles(): array
    {
        return [
            self::NIVEL_NORMAL => 'Normal',
            self::NIVEL_ALTO => 'Alto (muy difícil)',
            self::NIVEL_OTRO => 'Otro',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function areas(): array
    {
        $areas = [];
        foreach ($this->definicion() as $clave => $area) {
            $areas[$clave] = $area['nombre'];
        }

        return $areas;
    }

    public function esNivel(string $nivel): bool
    {
        return isset($this->niveles()[$nivel]);
    }

    /**
     * Vacío significa el simulacro (14 por área). Un entero sustituye a ese reparto.
     */
    public function interpretarTotal(string $texto): ?int
    {
        $texto = trim($texto);
        if ($texto === '') {
            return null;
        }
        if (!preg_match('/^\d+$/', $texto)) {
            throw new \InvalidArgumentException('El número de preguntas tiene que ser un entero positivo.');
        }

        $total = (int) $texto;
        if ($total < 1 || $total > self::MAXIMO_PREGUNTAS) {
            throw new \InvalidArgumentException('El número de preguntas tiene que estar entre 1 y '.self::MAXIMO_PREGUNTAS.'.');
        }

        return $total;
    }

    /**
     * Texto libre del nivel «Otro». Vacío no vale: hay que describir la dificultad.
     */
    public function interpretarNivelLibre(string $texto): string
    {
        $texto = trim(preg_replace('/\s+/u', ' ', $texto) ?? '');
        if ($texto === '') {
            throw new \InvalidArgumentException('Escribe el nivel de dificultad.');
        }
        if (mb_strlen($texto) > self::MAXIMO_NIVEL) {
            throw new \InvalidArgumentException('El nivel de dificultad no puede pasar de '.self::MAXIMO_NIVEL.' caracteres.');
        }

        return $texto;
    }

    /**
     * Instrucción opcional del administrador. Vacía no cambia el prompt.
     * Si choca con el resto, el texto generado le da prioridad.
     */
    public function interpretarInstruccion(?string $texto): ?string
    {
        $texto = str_replace(["\r\n", "\r"], "\n", $texto ?? '');
        $texto = trim($texto);
        if ($texto === '') {
            return null;
        }
        if (mb_strlen($texto) > self::MAXIMO_INSTRUCCION) {
            throw new \InvalidArgumentException('La instrucción extra no puede pasar de '.self::MAXIMO_INSTRUCCION.' caracteres.');
        }

        return $texto;
    }

    /**
     * null significa las seis áreas, en el orden del examen.
     * Una lista vacía o sin claves válidas se devuelve vacía.
     *
     * @param list<string>|null $areas
     * @return list<string>
     */
    public function normalizar(?array $areas): array
    {
        $orden = array_keys($this->definicion());
        if ($areas === null) {
            return $orden;
        }

        $pedidas = [];
        foreach ($areas as $area) {
            if (is_string($area) && in_array($area, $orden, true)) {
                $pedidas[$area] = true;
            }
        }

        $seleccion = [];
        foreach ($orden as $clave) {
            if (isset($pedidas[$clave])) {
                $seleccion[] = $clave;
            }
        }

        return $seleccion;
    }

    /**
     * @param list<string> $claves áreas ya normalizadas y no vacías
     *
     * @return array{porArea: array<string, int>, total: int, minutos: int, personalizado: bool}
     */
    public function planificar(array $claves, ?int $preguntas): array
    {
        if ($claves === []) {
            throw new \InvalidArgumentException('Selecciona al menos un área.');
        }

        $n = count($claves);
        if ($preguntas === null) {
            $porArea = [];
            foreach ($claves as $clave) {
                $porArea[$clave] = self::PREGUNTAS_POR_AREA;
            }

            return [
                'porArea' => $porArea,
                'total' => $n * self::PREGUNTAS_POR_AREA,
                'minutos' => $n * self::MINUTOS_POR_AREA,
                'personalizado' => false,
            ];
        }

        if ($preguntas < 1 || $preguntas > self::MAXIMO_PREGUNTAS) {
            throw new \InvalidArgumentException('El número de preguntas tiene que estar entre 1 y '.self::MAXIMO_PREGUNTAS.'.');
        }
        if ($preguntas < $n) {
            throw new \InvalidArgumentException("Hacen falta al menos {$n} preguntas para cubrir las áreas elegidas.");
        }

        $base = intdiv($preguntas, $n);
        $resto = $preguntas % $n;
        $porArea = [];
        foreach ($claves as $indice => $clave) {
            $porArea[$clave] = $base + ($indice < $resto ? 1 : 0);
        }

        return [
            'porArea' => $porArea,
            'total' => $preguntas,
            'minutos' => max(1, (int) round($preguntas * self::MINUTOS_POR_AREA / self::PREGUNTAS_POR_AREA)),
            'personalizado' => true,
        ];
    }

    /**
     * @param list<string>|null $areas
     */
    public function generar(string $nivel, ?array $areas = null, ?int $preguntas = null, ?string $nivelLibre = null, ?string $instruccion = null): string
    {
        if (!$this->esNivel($nivel)) {
            throw new \InvalidArgumentException('Nivel de dificultad no válido.');
        }

        $textoLibre = null;
        if ($nivel === self::NIVEL_OTRO) {
            $textoLibre = $this->interpretarNivelLibre($nivelLibre ?? '');
        }

        $claves = $this->normalizar($areas);
        $plan = $this->planificar($claves, $preguntas);
        $total = $plan['total'];
        $minutos = $plan['minutos'];
        $porArea = $plan['porArea'];
        $maximo = $total * 3;
        $bloqueNivel = $this->bloqueNivel($nivel, $claves, $textoLibre);
        $lamina = $this->bloqueLamina($claves, $porArea['memoria'] ?? 0);
        $estructura = $this->estructura($claves, $total, $minutos, $maximo, $porArea['memoria'] ?? 0);
        $cierre = $this->antesDeEntregar($claves);
        $consejos = $this->consejos($claves);
        $prioridad = $this->prioridadTotal($plan);
        $instruccion = $this->interpretarInstruccion($instruccion);
        $bloqueExtra = '';
        $cierreExtra = '';
        if ($instruccion !== null) {
            $bloqueExtra = "INSTRUCCIÓN EXTRA\n".$instruccion."\n\n"
                ."Si esta instrucción entra en conflicto con cualquier otra regla de este prompt, manda lo escrito en esta instrucción y adapta el resto para cumplirla.\n\n";
            $cierreExtra = "\nSi la instrucción extra entra en conflicto con alguna comprobación anterior, manda la instrucción extra.\n";
        }

        return <<<PROMPT
Genera un simulacro NUEVO de la prueba aptitudinal psicotécnica de Policía Local
(formato del proceso unificado de Baleares), con preguntas originales y distintas
a las de simulacros anteriores, y entrégamelo en PDF con la imagen de Bispol.

{$bloqueExtra}ARCHIVO DE REFERENCIA
- Te adjunto el PDF «Simulacro_psicotecnico_Bispol». Copia solo su maqueta: portada, cabecera, pie, colores, tipografías, franjas de título, márgenes, tamaño de página, numeración y la forma tipográfica de enunciado y opciones.
- No copies sus preguntas. El archivo marca la maqueta, no el tipo de ejercicio: en cada aptitud entran todos los tipos de su lista. Si una indicación de estilo de este texto no coincide con el archivo, manda el archivo en la maqueta y este mensaje en los ejercicios.
{$this->alcance($claves)}
{$this->tiposDeEjercicio($claves)}
{$this->preguntasIndependientes()}
{$this->maquetaParaRecortar()}
{$this->huecosConBarraBaja()}
FORMATO DEL EXAMEN
- {$total} preguntas, 4 opciones (A–D), una sola correcta. Reparte la letra correcta al azar.
{$prioridad}{$this->listadoAreas($claves, $porArea)}
{$bloqueNivel}
{$lamina}
{$estructura}
IMAGEN DE BISPOL
- Cabecera en todas las páginas: el logo pequeño en azul marino a la izquierda
  y «SIMULACRO PSICOTÉCNICO · PRUEBA APTITUDINAL» a la derecha.
- Pie: «bispol.es · info@bispol.es · 620 17 62 59» y «página / total».
- Títulos de sección en franjas azul marino #312d45 con texto blanco en
  mayúsculas espaciadas y una estrella ★ delante.
- Títulos en Montserrat y texto en Inter. Para las piezas y cuadrículas de
  las figuras usa el lila #8a84b8, para que no se confundan con el negro.

{$consejos}

{$cierre}{$cierreExtra}
PROMPT;
    }

    /**
     * @param list<string> $claves
     */
    private function alcance(array $claves): string
    {
        if (count($claves) === count($this->definicion())) {
            return '';
        }

        $nombres = array_map(fn (string $clave): string => $this->definicion()[$clave]['nombre'], $claves);
        $lista = $this->unir($nombres);
        if (count($claves) === 1) {
            return "Es un simulacro de una sola aptitud: {$lista}. No incluyas ninguna otra.\n";
        }

        return "Es un ómnibus solo de estas aptitudes: {$lista}. No incluyas ninguna otra.\n";
    }

    /**
     * @param list<string> $claves
     */
    private function tiposDeEjercicio(array $claves): string
    {
        $lineas = [
            'TIPO DE EJERCICIO',
            '- En cada aptitud tiene que haber al menos una pregunta de cada tipo de su lista.',
            '- Si hay más preguntas que tipos, las que sobran repiten tipos elegidos al azar. No hace falta repetir todos: elige cuáles se repiten.',
            '- Si hay menos preguntas que tipos, cada pregunta es de un tipo distinto. No repitas ninguno hasta haber agotado la lista.',
            '- El reparto no depende de cuál salga en el PDF de referencia.',
        ];
        foreach ($claves as $clave) {
            $area = $this->definicion()[$clave];
            $lineas[] = '- '.$area['nombre'].': '.$this->unir($area['tipos']).'.';
        }

        return implode("\n", $lineas)."\n";
    }

    private function preguntasIndependientes(): string
    {
        return <<<'INDEP'
PREGUNTAS INDEPENDIENTES
- Cada pregunta se resuelve sola. No puede depender de la anterior ni de la siguiente, ni compartir con ellas la figura, la clave, la tabla o los datos.
- Prohibido «la misma figura», «la misma clave», «el mismo grupo», «como la anterior», «con el modelo anterior» o cualquier remisión a otro número.
- Si una pregunta necesita un dibujo, una clave, una tabla o unos datos, van dentro de esa pregunta, aunque la de al lado use un material parecido.
- Cada lámina de memoria la comparten solo las preguntas de ese mismo tipo. Ninguna pregunta se apoya en la respuesta de otra.
INDEP;
    }

    private function maquetaParaRecortar(): string
    {
        return <<<'RECORTE'
MAQUETA PARA QUE CADA PREGUNTA SE PUEDA RECORTAR ENTERA
- Cada pregunta es un bloque vertical y no se parte entre dos páginas. Si no cabe entera, pasa el número, el enunciado, las marcas, la caja y las opciones juntos a la página siguiente.
- Orden, de arriba abajo, sin poner nada en paralelo:
  1. El número, solo, en el margen izquierdo.
  2. El enunciado: solo la frase de la pregunta. Sin cifras del dibujo, sin tablas, sin flechas, sin «como», sin el «?» de la figura y sin las letras A–D.
  3. Una línea que contiene únicamente [[IMG]]. Nada más en esa línea.
  4. Una sola caja cerrada con todo lo que debe salir en la imagen: dibujo, plano, tabla, horas, símbolos, etiquetas y, al final de esa misma caja, las opciones A–D.
  5. Una línea que contiene únicamente [[FIN]]. Nada más en esa línea.
- [[IMG]] abre la imagen y [[FIN]] la cierra. Entre las dos marcas no puede faltar nada de la pregunta, y fuera de ellas no puede quedar nada del dibujo ni de las opciones.
- No traduzcas, no adornes y no cambies esas marcas. No las metas dentro de la caja ni en la misma línea que el enunciado o una opción.
- El número y el enunciado quedan antes de [[IMG]]. Los puntos del plano, el norte, las flechas y el resto de marcas van dentro de la caja.
- La caja no toca el pie de página, la franja ★ de la sección siguiente ni el número de la pregunta siguiente, y no se sale de los márgenes.
RECORTE;
    }

    private function huecosConBarraBaja(): string
    {
        return <<<'BLANCOS'
HUECOS DEL ENUNCIADO
- Cuando la pregunta deja un blanco para completar (una analogía «PALABRA es a ___ lo que OTRA es a ___», una frase incompleta o cualquier hueco), ese hueco se escribe con barras bajas: tres caracteres _ seguidos, así: ___.
- El enunciado no puede empezar solamente por la letra A, B, C o D. «A 25 km/h, un coche…» se escribe «Un coche circula a 25 km/h…».
- Prohibido pintar el hueco como un cuadrado, una caja, un recuadro o un símbolo: □, ▢, ☐, ■, ◽, ⬜, ◻ o cualquier glifo parecido. Aunque el PDF de referencia marque el hueco con un cuadrado, no lo copies.
- Correcto: «ESTROFA es a ___ lo que ESLABÓN es a ___». Incorrecto: «ESTROFA es a □ lo que ESLABÓN es a □».
- Si una opción también lleva un hueco, ese hueco es igualmente ___, nunca un cuadrado.
BLANCOS;
    }

    /**
     * @param array{personalizado: bool, total: int} $plan
     */
    private function prioridadTotal(array $plan): string
    {
        if (!$plan['personalizado']) {
            return '';
        }

        $total = $plan['total'];

        return "- Este total ({$total}) manda sobre las 14 preguntas por aptitud del simulacro y sobre el reparto del PDF de referencia. Respeta los tramos de abajo.\n";
    }

    /**
     * @param list<string> $claves
     * @param array<string, int> $porArea
     */
    private function listadoAreas(array $claves, array $porArea): string
    {
        $n = count($claves);
        $aptitud = $n === 1 ? '1 aptitud' : "{$n} aptitudes";
        $cierre = $n === count($this->definicion()) ? 'en este orden:' : 'en este orden y ninguna más:';
        $cantidades = array_values($porArea);
        $cabecera = count(array_unique($cantidades)) === 1
            ? "{$aptitud} × {$cantidades[0]} preguntas"
            : "{$aptitud}, ".array_sum($cantidades).' preguntas repartidas';
        $lineas = ["- {$cabecera}, {$cierre}"];
        $desde = 1;
        foreach ($claves as $indice => $clave) {
            $hasta = $desde + $porArea[$clave] - 1;
            $area = $this->definicion()[$clave];
            $numero = $indice + 1;
            $lineas[] = "  {$numero}. {$area['nombre']} ({$desde}–{$hasta}): {$area['detalle']}";
            $desde = $hasta + 1;
        }

        return implode("\n", $lineas);
    }

    /**
     * @param list<string> $claves
     */
    private function bloqueNivel(string $nivel, array $claves, ?string $textoLibre = null): string
    {
        if ($nivel === self::NIVEL_OTRO) {
            return $this->generalLibre($textoLibre ?? '');
        }

        $lineas = [$nivel === self::NIVEL_ALTO ? $this->generalAlto() : $this->generalNormal()];
        foreach ($claves as $clave) {
            $lineas[] = $this->definicion()[$clave][$nivel];
        }
        if ($nivel === self::NIVEL_ALTO) {
            $lineas[] = '- Si dos opciones se pueden defender, reescribe la pregunta.';
        }

        return implode("\n", $lineas);
    }

    /**
     * @param list<string> $claves
     */
    private function bloqueLamina(array $claves, int $preguntasMemoria): string
    {
        if (!in_array('memoria', $claves, true)) {
            return "LÁMINA DE MEMORIA\n- No incluyas lámina de memoria: este simulacro no lleva memoria visual.\n";
        }

        return <<<LAMINA
LÁMINA DE MEMORIA
- Una página por cada tipo de memoria que uses, solo con el material de ese tipo, sin preguntas ni soluciones.
- Las preguntas de un mismo tipo pueden compartir su lámina. Entre todas tienen que dar para {$preguntasMemoria} preguntas distintas.
LAMINA;
    }

    /**
     * @param list<string> $claves
     */
    private function estructura(array $claves, int $total, int $minutos, int $maximo, int $preguntasMemoria): string
    {
        $n = count($claves);
        $aptitudes = $n === 1 ? 'la aptitud' : "las {$n} aptitudes";
        if (in_array('memoria', $claves, true)) {
            $tiempo = "3 min de memorización sin tomar notas, 8 min de espera, {$minutos} min para las\n   {$total} preguntas (las {$preguntasMemoria} primeras sobre las láminas)";
        } else {
            $tiempo = "{$minutos} min para las {$total} preguntas";
        }

        $pasos = [
            "1. Portada: bloque azul marino #312d45 con el logo adjunto en blanco (la gorra\n   en blanco con sus detalles en azul marino), título «Simulacro psicotécnico»\n   y subtítulo «PRUEBA APTITUDINAL · POLICÍA LOCAL». Debajo del subtítulo,\n   las instrucciones: {$tiempo}, puntuación +3 por acierto,\n   −1 por fallo, 0 en blanco, máximo {$maximo}. Añade una tabla con {$aptitudes}\n   y su rango de preguntas. Cada aptitud se escribe «Preguntas N–M», también si solo hay una («Preguntas 3–3»).",
        ];
        $numero = 2;
        if (in_array('memoria', $claves, true)) {
            $pasos[] = "{$numero}. Láminas de memoria, una por cada tipo de memoria que salga en el examen.";
            ++$numero;
        }
        $pasos[] = "{$numero}. Preguntas, agrupadas por aptitud.";
        ++$numero;
        $pasos[] = "{$numero}. Soluciones: número, letra correcta y explicación breve de cada pregunta.\n   La hoja empieza con una línea que dice exactamente SOLUCIONES, sin estrella y sin separar las letras.\n   Debajo, una solución por pregunta y nada más: «1. B — explicación». La letra es A, B, C o D.\n   No pongas el nombre de la aptitud entre las soluciones.";
        ++$numero;
        $pasos[] = "{$numero}. Consejos, al final de todo y después de las soluciones: un bloque por cada aptitud incluida, con cómo resolver los tipos de ejercicio usados en esa área. Si un tipo se puede resolver sin ecuación, explica ese método. La ecuación solo cuando no haya una forma más clara.";

        $lista = implode("\n", $pasos);

        return <<<PDF
ESTRUCTURA DEL PDF (A4)
{$lista}
No incluyas hoja de respuestas, ni notas sobre el centil o el baremo, ni
frases del tipo «preguntas originales» o «las soluciones están al final».
PDF;
    }

    /**
     * Consejos que cierran el PDF, solo de las aptitudes incluidas.
     *
     * @param list<string> $claves
     */
    private function consejos(array $claves): string
    {
        $lineas = [
            'CONSEJOS AL FINAL DEL PDF',
            '- Después de las soluciones, como última parte del documento, escribe un apartado de consejos: uno por cada aptitud de este examen, sobre los tipos de ejercicio usados en ella.',
            '- Cuenta cómo se resuelve. Si ese tipo tiene un método sin ecuación, prefiérelo y explícalo con palabras, con un gesto o con un ejemplo corto. Una ecuación solo si no hay una forma más clara.',
        ];
        foreach ($claves as $clave) {
            $area = $this->definicion()[$clave];
            $lineas[] = '- '.$area['nombre'].': '.$area['consejo'];
        }

        return implode("\n", $lineas);
    }

    /**
     * @param list<string> $claves
     */
    private function antesDeEntregar(array $claves): string
    {
        if (count($claves) === count($this->definicion())) {
            return <<<'CIERRE'
ANTES DE ENTREGAR
- Comprueba con código cada respuesta: los recuentos, las series, los
  pliegues de los cubos, que las piezas sean asimétricas y que en cada
  pregunta haya 4 opciones distintas y una sola correcta.
- Revisa visualmente el PDF y envíamelo.
- Confirma que en cada aptitud sale al menos una pregunta de cada tipo de su lista cuando hay preguntas suficientes, y que las repeticiones, si sobran preguntas, se han elegido al azar.
- Confirma que cada pregunta es independiente: ninguna remite a la anterior ni reutiliza su figura, su clave o sus datos.
- Confirma que cada pregunta cabe en una sola página y que [[IMG]] queda justo antes de la caja y [[FIN]] justo después de las opciones.
- Confirma que ningún hueco del enunciado ni de las opciones es un cuadrado: todos están escritos con ___.
- Confirma que ningún enunciado empieza solamente por la letra A, B, C o D.
- Confirma que, después de las soluciones, hay consejos de cada aptitud incluida y que, si el ejercicio se puede resolver sin ecuación, el consejo explica ese método.
CIERRE;
        }

        $partes = ['que en cada pregunta haya 4 opciones distintas y una sola correcta'];
        if (in_array('numerico', $claves, true) || in_array('abstracto', $claves, true)) {
            array_unshift($partes, 'las series');
        }
        if (in_array('atencion', $claves, true) || in_array('memoria', $claves, true)) {
            array_unshift($partes, 'los recuentos');
        }
        if (in_array('espacial', $claves, true)) {
            $partes[] = 'los pliegues de los cubos y que las piezas sean asimétricas';
        }

        $comprobacion = $this->unir($partes);

        $memoria = "\n- Confirma que en cada aptitud sale al menos una pregunta de cada tipo de su lista cuando hay preguntas suficientes, y que las repeticiones, si sobran preguntas, se han elegido al azar.";

        return <<<CIERRE
ANTES DE ENTREGAR
- Comprueba con código cada respuesta: {$comprobacion}.
- Revisa visualmente el PDF y envíamelo.
- Confirma que cada pregunta es independiente: ninguna remite a la anterior ni reutiliza su figura, su clave o sus datos.
- Confirma que cada pregunta cabe en una sola página y que [[IMG]] queda justo antes de la caja y [[FIN]] justo después de las opciones.
- Confirma que ningún hueco del enunciado ni de las opciones es un cuadrado: todos están escritos con ___.
- Confirma que ningún enunciado empieza solamente por la letra A, B, C o D.
- Confirma que, después de las soluciones, hay consejos de cada aptitud incluida y que, si el ejercicio se puede resolver sin ecuación, el consejo explica ese método.{$memoria}
CIERRE;
    }

    /**
     * @param list<string> $partes
     */
    private function unir(array $partes): string
    {
        $partes = array_values($partes);
        $n = count($partes);
        if ($n <= 1) {
            return $partes[0] ?? '';
        }
        $ultima = array_pop($partes);

        return implode(', ', $partes).' y '.$ultima;
    }

    private function generalNormal(): string
    {
        return <<<'NIVEL'
- Dificultad: normal, la de una convocatoria estándar. Cada pregunta se resuelve en uno o dos pasos y el enunciado dice con claridad qué hay que hacer.
NIVEL;
    }

    private function generalLibre(string $texto): string
    {
        return <<<NIVEL
- Dificultad: {$texto}. Ese nivel manda sobre el de una convocatoria estándar y sobre el nivel alto. Adáptalo en cada aptitud: vocabulario, cifras, pasos y lo que hay que memorizar o contar.
- El reparto de tipos no cambia. Sigue habiendo una sola respuesta correcta y el enunciado dice con claridad qué hay que hacer.
NIVEL;
    }

    private function generalAlto(): string
    {
        return <<<'NIVEL'
- Dificultad: alto. Tiene que ser muy difícil, en el extremo de una
  convocatoria exigente. Sigue habiendo una sola respuesta correcta y cada pregunta se resuelve
  en menos de un minuto, pero hacen falta varios pasos: quien se quede en el
  primero tiene que caer en un distractor que también está entre las opciones.
NIVEL;
    }

    /**
     * @return array<string, array{nombre: string, detalle: string, tipos: list<string>, normal: string, alto: string, consejo: string}>
     */
    private function definicion(): array
    {
        return [
            'memoria' => [
                'nombre' => 'Memoria visual',
                'detalle' => 'preguntas sobre láminas. Cada tipo de la lista aparece al menos una vez, con su propio soporte.',
                'tipos' => ['escena', 'plano con símbolos', 'panel de señales', 'fichas de personas', 'objetos sobre una mesa', 'secuencia de viñetas', 'expositor con etiquetas'],
                'normal' => '- Memoria: elementos bien distinguibles. Pregunta por un dato principal de la lámina nueva (qué había, de qué color, cuántos o dónde).',
                'alto' => '- Memoria: en la lámina nueva, acerca elementos parecidos para que se confundan. Pregunta por un detalle secundario, no por lo que más destaca.',
                'consejo' => 'Antes de que quiten la lámina, recórrela por zonas y di en voz baja qué hay en cada una y un detalle que la distinga. No intentes grabarlo todo: quédate con el sitio, el color y la cantidad. Al responder, descarta primero lo que sabes que no estaba.',
            ],
            'verbal' => [
                'nombre' => 'Razonamiento verbal',
                'detalle' => 'todos los tipos de la lista, al menos una pregunta de cada uno.',
                'tipos' => ['sinónimos', 'antónimos', 'analogías', 'palabra que no encaja', 'definiciones', 'ortografía', 'refranes', 'frase correcta', 'ordenar palabras para formar una frase', 'completar oraciones', 'palabras del mismo campo'],
                'normal' => '- Verbal: relaciones simples y vocabulario frecuente. Ortografía y refranes sin trampas de redacción.',
                'alto' => '- Verbal: analogías con un matiz (parte/todo, grado o función) y un distractor que solo cumple la mitad de la relación. En ortografía y frase correcta, el fallo tiene que ser fino.',
                'consejo' => 'Pon la relación en una frase corta («es una parte de», «sirve para», «es lo contrario de») y comprueba que esa misma frase vale en el segundo par antes de mirar las opciones. En la palabra que no encaja, busca qué comparten las otras tres. El sinónimo es la palabra que podría ocupar su sitio en una frase.',
            ],
            'numerico' => [
                'nombre' => 'Razonamiento numérico',
                'detalle' => 'todos los tipos de la lista, al menos una pregunta de cada uno.',
                'tipos' => ['series', 'reglas de tres', 'porcentajes', 'medias', 'fracciones', 'repartos', 'mezclas', 'edades', 'relojes', 'velocidad, tiempo y distancia', 'descuentos', 'calendarios', 'áreas y perímetros', 'lectura de una tabla o una gráfica'],
                'normal' => '- Numérico: series de un solo patrón y problemas de un cálculo (una proporción, un porcentaje, una media o una ecuación sencilla).',
                'alto' => '- Numérico: series con dos patrones alternos, porcentajes encadenados o una media en dos pasos. Las cifras que salen si el cálculo se queda a medias van como opciones.',
                'consejo' => 'En una serie, di el salto de un número al siguiente (cuánto sube, baja o si se turnan dos saltos) en vez de plantear una ecuación. En un porcentaje, piensa «de cada 100» o en mitades, cuartos y décimas, y ajusta. En una media, iguala los números hacia el centro. Usa una ecuación solo si no ves el salto.',
            ],
            'abstracto' => [
                'nombre' => 'Razonamiento abstracto',
                'detalle' => 'todos los tipos de la lista, al menos una pregunta de cada uno, dibujados en SVG.',
                'tipos' => ['series de figuras', 'matrices', 'figura que no encaja', 'analogías de figuras', 'dominós', 'secuencias de giro, número o relleno'],
                'normal' => '- Abstracto: una sola regla (forma, número, giro o relleno) dentro de cada tipo. Sigue dibujándolas en SVG.',
                'alto' => '- Abstracto: dos reglas a la vez dentro de cada tipo. Las opciones erróneas cumplen solo una de las dos. Siguen dibujadas en SVG.',
                'consejo' => 'Tapa las opciones y di en voz alta qué cambia de una figura a la siguiente: la forma, cuántas hay, hacia dónde gira o cómo se rellena. Imagina la que toca y solo entonces mira cuál coincide. Si hay dos cambios, comprueba los dos; la opción que solo cumple uno es el señuelo.',
            ],
            'espacial' => [
                'nombre' => 'Razonamiento espacial',
                'detalle' => 'todos los tipos de la lista, al menos una pregunta de cada uno, dibujados en SVG.',
                'tipos' => ['desarrollos de cubos', 'giros', 'reflejos', 'recuento de cubos', 'piezas que encajan', 'vistas de planta, alzado y perfil', 'plegado de papel', 'rotación de un sólido'],
                'normal' => '- Espacial: una sola transformación dentro de cada tipo. Siguen en SVG y son asimétricas.',
                'alto' => '- Espacial: dos transformaciones combinadas dentro de cada tipo. Incluye la imagen especular de la solución como distractor. Todo en SVG, con piezas asimétricas.',
                'consejo' => 'Haz un solo movimiento cada vez: gira, o dobla una cara y di con cuál queda pegada. Para desechar el reflejo, fíjate en una marca que no sea simétrica y mira si queda a la izquierda o a la derecha. Se sigue la pieza con el dedo sobre el dibujo, sin fórmula.',
            ],
            'atencion' => [
                'nombre' => 'Atención',
                'detalle' => 'todos los tipos de la lista, al menos una pregunta de cada uno.',
                'tipos' => ['contar símbolos', 'buscar diferencias', 'comparar filas de letras o números', 'tachar según una consigna', 'localizar el elemento distinto', 'seguir una clave de sustitución', 'matrices de letras'],
                'normal' => '- Atención: el objetivo se distingue sin una excepción escondida en la consigna.',
                'alto' => '- Atención: filas largas y una consigna con una excepción explícita. El error de contar de más o de menos es una de las opciones.',
                'consejo' => 'Lee la consigna una vez y subraya la excepción, si la hay. Cuenta de cinco en cinco o por parejas, no de uno en uno toda la fila. Compara columna a columna. Si dudas, vuelve a contar solo el tramo donde te has parado.',
            ],
        ];
    }
}
