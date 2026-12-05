# Lee un simulacro psicotécnico en PDF y escribe los ejercicios en JSON.
# Uso: extraer_ejercicios_psicotecnico.py entrada.pdf carpeta_destino prefijo_url

import json
import re
import sys
from pathlib import Path

import pymupdf as fitz


def sin_acentos(texto):
    return texto.translate(str.maketrans("áéíóúüñÁÉÍÓÚÜÑ", "aeiouunAEIOUUN"))


def leer_categorias(texto_portada):
    """Lee el cuadro de la portada: «Razonamiento verbal / Preguntas 1–14»."""
    plano = re.sub(r"\s+", " ", sin_acentos(texto_portada))
    claves = {
        "memoria visual": "memoria",
        "razonamiento verbal": "verbal",
        "razonamiento numerico": "numerico",
        "razonamiento abstracto": "abstracto",
        "razonamiento espacial": "espacial",
        "atencion": "atencion",
    }
    patron = re.compile(
        r"(memoria visual|razonamiento verbal|razonamiento numerico|razonamiento abstracto|razonamiento espacial|atencion)\s+preguntas?\s+(\d+)(?:\s*[-–—]\s*(\d+))?",
        re.I,
    )
    tramos = []
    for coincidencia in patron.finditer(plano):
        inicio = int(coincidencia.group(2))
        fin = int(coincidencia.group(3) or coincidencia.group(2))
        if 1 <= inicio <= fin <= 200:
            tramos.append((claves[coincidencia.group(1).lower()], inicio, fin))
    return tramos


def tipo_de(numero, tramos):
    for clave, inicio, fin in tramos:
        if inicio <= numero <= fin:
            return clave
    return None


def numeros_de(tramos, memoria=False):
    numeros = []
    for clave, inicio, fin in tramos:
        if clave == "memoria" and not memoria:
            continue
        numeros.extend(range(inicio, fin + 1))
    return numeros


def resto_de_inicio(linea, esperado):
    exacto = str(esperado)
    if linea == exacto:
        return ""
    prefijo = exacto + " "
    if linea.startswith(prefijo):
        resto = linea[len(prefijo):].strip()
        if resto:
            return resto
    return None


def lineas_utiles(texto):
    utiles = []
    for linea in texto.splitlines():
        s = linea.strip()
        if not s or s.startswith(("S I M U L", "bispol.es", "===== PAGE")):
            continue
        if re.fullmatch(r"\d+\s*/\s*\d+", s) or s.startswith("★"):
            continue
        if es_marca_de_imagen(s):
            continue
        utiles.append(s)
    return utiles


def es_inicio(lineas, indice, esperado):
    resto = resto_de_inicio(lineas[indice], esperado)
    if resto is None:
        return False
    # «20 ¿Qué palabra…» es el arranque. Un «20» suelto puede ser una opción.
    if resto != "":
        return True
    if indice + 1 >= len(lineas):
        return True
    siguiente = lineas[indice + 1]
    if siguiente in ("A", "B", "C", "D", "E", "F", "?") or re.fullmatch(r"\d+", siguiente):
        return False
    return True


def texto_de_opcion(linea):
    """Devuelve (letra, texto) si la línea es una opción.

    «A» sola es la marca. «A 2948 HKZ» lleva la marca y el texto juntos.
    «B C D» es una fila de un dibujo, no una opción.
    """
    coincidencia = re.fullmatch(r"([A-D])(?:\s+(\S.*))?", linea)
    if not coincidencia:
        return None
    resto = (coincidencia.group(2) or "").strip()
    if resto and all(re.fullmatch(r"[A-Z]", parte) for parte in resto.split()):
        return None
    return coincidencia.group(1), resto


def parece_enunciado(resto):
    """Frase de la pregunta. La «A» del principio es la preposición, no la opción.

    «25 km/h, un coche tarda…» o una frase con interrogación son el enunciado.
    «2948 HKZ» o «25 km/h» son el texto de una respuesta.
    """
    if not resto:
        return False
    if "?" in resto or "¿" in resto:
        return True
    if resto.rstrip()[-1:] in ",;:":
        return True
    if len(resto.split()) >= 8:
        return True
    palabras = re.findall(r"[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]+", resto)
    funcionales = {
        "un", "una", "unos", "unas", "el", "la", "los", "las",
        "de", "del", "en", "que", "por", "para", "con", "al",
        "se", "su", "sus", "como", "si", "y", "o",
    }
    bajas = [sin_acentos(palabra).lower() for palabra in palabras]
    return any(palabra in funcionales for palabra in bajas) and len(bajas) >= 3


def continuacion_de_enunciado(lineas, indice):
    """Junta la línea que empieza por A–D con lo que sigue, hasta la opción real."""
    leida = texto_de_opcion(lineas[indice])
    if not leida or not leida[1]:
        return ""
    trozos = [leida[1]]
    for siguiente in lineas[indice + 1:indice + 8]:
        marca = texto_de_opcion(siguiente)
        if marca and (not marca[1] or marca[0] != leida[0]):
            break
        if siguiente in ("A", "B", "C", "D", "E", "F", "?"):
            break
        trozos.append(siguiente)
    return " ".join(trozos)


def es_marca_de_opcion(letra, opcion, texto):
    if opcion is None:
        return True
    if texto != "":
        return True
    # La misma letra otra vez, u otra que no sigue el orden, es el texto de la opción
    # (en un cubo la respuesta puede ser «A» o «D»). A, B, C y D seguidas siguen siendo marcas.
    if letra == opcion:
        return False
    return letra == chr(ord(opcion) + 1)


def leer_preguntas(texto):
    lineas = lineas_utiles(texto)
    preguntas = {}
    actual = None
    opcion = None
    esperado = 1
    indice = 0
    while indice < len(lineas):
        if esperado <= 84 and es_inicio(lineas, indice, esperado):
            actual = esperado
            esperado += 1
            resto = resto_de_inicio(lineas[indice], actual) or ""
            preguntas[actual] = {"enunciado": [], "opciones": {"A": "", "B": "", "C": "", "D": ""}}
            if resto:
                preguntas[actual]["enunciado"].append(resto)
            opcion = None
            indice += 1
            continue
        s = lineas[indice]
        if actual is not None:
            leida = texto_de_opcion(s)
            if (
                leida
                and opcion is None
                and parece_enunciado(continuacion_de_enunciado(lineas, indice))
            ):
                preguntas[actual]["enunciado"].append(s)
            elif leida and es_marca_de_opcion(leida[0], opcion, preguntas[actual]["opciones"].get(opcion, "") if opcion else ""):
                opcion = leida[0]
                preguntas[actual]["opciones"][opcion] = leida[1]
            elif opcion:
                previa = preguntas[actual]["opciones"][opcion]
                preguntas[actual]["opciones"][opcion] = (previa + " " + s).strip()
            else:
                preguntas[actual]["enunciado"].append(s)
        indice += 1
    return preguntas


def es_titulo_soluciones(linea):
    """«SOLUCIONES» o «★S O LU C I O N E S»: el título con las letras sueltas también vale."""
    compacta = re.sub(r"[^A-Za-z]", "", sin_acentos(linea))
    return compacta.upper() == "SOLUCIONES"


def indice_soluciones(texto):
    for coincidencia in re.finditer(r"(?m)^[^\n]*", texto):
        if es_titulo_soluciones(coincidencia.group(0)):
            return coincidencia.start()
    return -1


def leer_soluciones(texto):
    soluciones = {}
    for coincidencia in re.finditer(
        r"(?m)^(\d+)\.\s+([A-D])\s+[—–\-]\s+(.+?)(?=\n\d+\.\s+[A-D]\s+[—–\-]|\n★|\n===== PAGE|\Z)",
        texto,
        re.S,
    ):
        soluciones[int(coincidencia.group(1))] = (
            coincidencia.group(2),
            limpiar_solucion(coincidencia.group(3)),
        )
    return soluciones


def limpiar_solucion(texto):
    lineas = []
    for linea in texto.splitlines():
        s = linea.strip()
        if not s or s.startswith(("S I M U L", "★")) or "bispol.es" in s.lower():
            continue
        if re.fullmatch(r"\d+\s*/\s*\d+", s):
            continue
        if re.fullmatch(r"(?:[A-ZÁÉÍÓÚÜÑ]\s+){4,}[A-ZÁÉÍÓÚÜÑ]", s):
            continue
        lineas.append(s)
    return re.sub(r"\s+", " ", " ".join(lineas)).strip()


def filas_entre(pagina, y0, y1):
    sueltas = []
    for bloque in pagina.get_text("dict")["blocks"]:
        if bloque.get("type") != 0:
            continue
        for linea in bloque["lines"]:
            texto = "".join(span["text"] for span in linea["spans"]).strip()
            if not texto:
                continue
            x0, y, _, y_fin = linea["bbox"]
            if y < y0 - 1 or y >= y1 - 1:
                continue
            if texto.startswith(("S I M U L", "★")) or "bispol.es" in texto.lower():
                continue
            if re.fullmatch(r"\d+\s*/\s*\d+", texto):
                continue
            sueltas.append((y, y_fin, x0, texto))
    sueltas.sort()
    filas = []
    for y, y_fin, x, texto in sueltas:
        if filas and abs(y - filas[-1][0]) <= 2:
            filas[-1][1] = max(filas[-1][1], y_fin)
            filas[-1][2].append((x, texto))
        else:
            filas.append([y, y_fin, [(x, texto)]])
    return filas


def y_de_opciones(pagina, y0, y1):
    lineas = [
        (recta, texto)
        for recta, texto in lineas_pagina(pagina)
        if y0 + 8 <= recta.y0 < y1 - 2 and recta.x0 < 160 and not es_pie(texto) and not es_marca_de_imagen(texto)
    ]
    textos = [texto for _, texto in lineas]
    for indice, (recta, texto) in enumerate(lineas):
        if texto in ("A", "B", "C", "D"):
            # El número de la opción puede quedar unos píxeles por encima de la letra.
            return recta.y0 - 6
        if texto_de_opcion(texto) and not parece_enunciado(continuacion_de_enunciado(textos, indice)):
            return recta.y0 - 6
    return y1


def parrafo_enunciado(pagina, numero, y0, y1):
    """El enunciado es el párrafo pegado al número.

    El plano, las tablas y las opciones empiezan más abajo, tras un hueco.
    Un número suelto del dibujo (el punto 4 del mapa) no alarga el enunciado
    aunque quede más a la izquierda que el texto.
    """
    textos = []
    anterior = None
    fondo = y0
    for y, y_fin, partes in filas_entre(pagina, y0, y_de_opciones(pagina, y0, y1)):
        partes.sort(key=lambda item: item[0])
        texto = " ".join(parte for _, parte in partes).strip()
        if not texto:
            continue
        if re.match(r"^★\s*[A-ZÁÉÍÓÚÑ]", texto) and "=" not in texto:
            break
        if es_marca_de_imagen(texto):
            break
        if anterior is not None and y - anterior > 22:
            break
        anterior = y
        fondo = max(fondo, y_fin)
        if re.fullmatch(str(numero), texto):
            continue
        textos.append(quitar_marcas(texto))
    enunciado = re.sub(r"\s+", " ", " ".join(parte for parte in textos if parte)).strip()
    enunciado = re.sub(rf"^{numero}\s+", "", enunciado).strip()
    return quitar_marcas(enunciado), fondo


def componer_enunciado(pagina, numero, y0, y1):
    enunciado, _ = parrafo_enunciado(pagina, numero, y0, y1)
    return enunciado


MARCA_INICIO = re.compile(r"\[\[\s*IMG\s*\]\]", re.I)
MARCA_FIN = re.compile(r"\[\[\s*FIN\s*\]\]", re.I)


def es_marca_de_imagen(texto):
    plano = texto.strip()
    return MARCA_INICIO.fullmatch(plano) is not None or MARCA_FIN.fullmatch(plano) is not None


def quitar_marcas(texto):
    limpio = MARCA_INICIO.sub(" ", texto)
    limpio = MARCA_FIN.sub(" ", limpio)
    return re.sub(r"\s+", " ", limpio).strip()


def numero_de_linea(texto):
    if re.fullmatch(r"\d+\s*/\s*\d+", texto):
        return None
    coincidencia = re.match(r"^(\d{1,2})(?:\s+\S.*)?$", texto)
    if not coincidencia:
        return None
    numero = int(coincidencia.group(1))
    if 1 <= numero <= 84:
        return numero
    return None


def posiciones(doc):
    encontradas = {}
    for indice, pagina in enumerate(doc):
        texto_pagina = pagina.get_text("text")
        if "LÁMINA DE MEMORIA" in texto_pagina or any(es_titulo_soluciones(linea) for linea in texto_pagina.splitlines()):
            continue
        for bloque in pagina.get_text("dict")["blocks"]:
            if bloque.get("type") != 0:
                continue
            for linea in bloque["lines"]:
                texto = "".join(span["text"] for span in linea["spans"]).strip()
                numero = numero_de_linea(texto)
                if linea["bbox"][0] < 55 and numero is not None and numero not in encontradas:
                    encontradas[numero] = (indice, linea["bbox"][1])
    return encontradas


def limite_de_pregunta(pagina, encontradas, numero, y):
    y1 = pagina.rect.height - 36
    for otro in range(numero + 1, 85):
        if otro in encontradas and encontradas[otro][0] == pagina.number:
            y1 = encontradas[otro][1] - 6
            break
    return y1


def lineas_pagina(pagina):
    lineas = []
    for bloque in pagina.get_text("dict")["blocks"]:
        if bloque.get("type") != 0:
            continue
        for linea in bloque["lines"]:
            texto = "".join(span["text"] for span in linea["spans"]).strip()
            if texto:
                lineas.append((fitz.Rect(linea["bbox"]), texto))
    lineas.sort(key=lambda item: (item[0].y0, item[0].x0))
    return lineas


def es_pie(texto):
    if texto.startswith("★") and "=" not in texto:
        return True
    return (
        texto.startswith("S I M U L")
        or "bispol.es" in texto.lower()
        or re.fullmatch(r"\d+\s*/\s*\d+", texto) is not None
    )


def fondo_visible(pagina, y_inicio, y_corte):
    """Último punto con texto o dibujo entre el enunciado y la pregunta siguiente."""
    fondo = y_inicio
    for recta, texto in lineas_pagina(pagina):
        if es_pie(texto) or recta.y1 <= y_inicio or recta.y0 >= y_corte:
            continue
        fondo = max(fondo, min(recta.y1, y_corte))
    for dibujo in pagina.get_drawings():
        recta = fitz.Rect(dibujo["rect"])
        if recta.y1 <= y_inicio or recta.y0 >= y_corte:
            continue
        fondo = max(fondo, min(recta.y1, y_corte))
    for info in pagina.get_image_info():
        recta = fitz.Rect(info["bbox"])
        if recta.y1 <= y_inicio or recta.y0 >= y_corte or recta.height < 2:
            continue
        fondo = max(fondo, min(recta.y1, y_corte))
    return fondo


def marcas_de_imagen(pagina, y0, y1):
    """[[IMG]] abre la imagen y [[FIN]] la cierra. Si no están, se recorta como siempre."""
    inicio = None
    fin = None
    for recta, texto in lineas_pagina(pagina):
        if recta.y0 < y0 - 2 or recta.y0 >= y1 - 2:
            continue
        plano = texto.strip()
        if inicio is None and MARCA_INICIO.fullmatch(plano):
            inicio = recta
        elif MARCA_FIN.fullmatch(plano):
            fin = recta
    return inicio, fin


def recortar(doc, encontradas, destino, numero):
    if numero not in encontradas:
        return False
    indice, y = encontradas[numero]
    pagina = doc[indice]
    y_siguiente = limite_de_pregunta(pagina, encontradas, numero, y)
    y_corte = y_siguiente
    for recta, texto in lineas_pagina(pagina):
        if recta.y0 < y - 2 or recta.y0 >= y_siguiente - 2:
            continue
        # «★ATENCIÓN» corta la pregunta. «★ = L» es un símbolo de la clave, no un título.
        if re.match(r"^★\s*[A-ZÁÉÍÓÚÑ]", texto) and "=" not in texto:
            y_corte = min(y_corte, recta.y0 - 4)
    _, enunciado_bottom = parrafo_enunciado(pagina, numero, y, y_siguiente)
    inicio, fin = marcas_de_imagen(pagina, y, y_siguiente)
    if inicio is not None:
        y_inicio = inicio.y1 + 2
    else:
        y_inicio = enunciado_bottom + 2
    if fin is not None and fin.y0 > y_inicio + 12:
        y_corte = fin.y0 - 2
    else:
        y_corte = min(y_corte, fondo_visible(pagina, y_inicio, y_corte) + 8)
    if y_corte - y_inicio < 20:
        return False
    recorte = fitz.Rect(28, y_inicio, pagina.rect.width - 24, y_corte)
    pagina.get_pixmap(matrix=fitz.Matrix(2, 2), clip=recorte).save(str(destino / f"{numero}.png"))
    return True


def main():
    if len(sys.argv) != 4:
        print(json.dumps({"error": "Uso: extraer_ejercicios_psicotecnico.py entrada.pdf carpeta prefijo"}))
        return 1

    pdf = Path(sys.argv[1])
    destino = Path(sys.argv[2])
    prefijo = sys.argv[3].rstrip("/")
    if not pdf.is_file():
        print(json.dumps({"error": "No se encuentra el PDF."}))
        return 1

    destino.mkdir(parents=True, exist_ok=True)
    documento = fitz.open(pdf)
    partes = []
    for indice, pagina in enumerate(documento):
        partes.append(f"\n\n===== PAGE {indice + 1} =====\n")
        partes.append(pagina.get_text("text"))
    texto = "".join(partes)
    marca = indice_soluciones(texto)
    if marca < 0:
        print(json.dumps({"error": "El PDF no trae la hoja de soluciones."}))
        return 1

    tramos = leer_categorias(documento[0].get_text("text"))
    if not tramos:
        print(json.dumps({"error": "El PDF no trae el resumen de categorías de la portada."}))
        return 1

    preguntas = leer_preguntas(texto[:marca])
    soluciones = leer_soluciones(texto[marca:])
    sitios = posiciones(documento)
    incluidos = numeros_de(tramos)
    for numero in incluidos:
        if numero not in sitios:
            continue
        recortar(documento, sitios, destino, numero)

    ejercicios = []
    errores = []
    anterior = ""
    for numero in incluidos:
        pregunta = preguntas.get(numero)
        solucion = soluciones.get(numero)
        if not pregunta or not solucion:
            errores.append(f"No se ha podido leer la pregunta {numero}.")
            continue
        enunciado = re.sub(r"\s+", " ", " ".join(pregunta["enunciado"])).strip()
        if numero in sitios:
            indice, y = sitios[numero]
            compuesto = componer_enunciado(
                documento[indice],
                numero,
                y,
                limite_de_pregunta(documento[indice], sitios, numero, y),
            )
            if compuesto:
                enunciado = compuesto
        opciones = pregunta["opciones"]
        figura = ""
        png = destino / f"{numero}.png"
        if png.is_file():
            figura = f'<img src="{prefijo}/{numero}.png" alt="Ejercicio {numero}">'
        # «La misma figura» reutiliza el dibujo anterior. «El mismo grupo» o «la misma clave» no.
        if (
            not figura
            and anterior
            and re.search(r"mism[oa]\s+(?:figura|dibujo|imagen|gr[aá]fico)", enunciado, re.I)
        ):
            figura = anterior
        if not figura:
            errores.append(f"La pregunta {numero} no se ha podido recortar.")
        ejercicios.append({
            "numero": numero,
            "tipo": tipo_de(numero, tramos),
            "enunciado": enunciado,
            "opcionA": opciones["A"] or "Figura A",
            "opcionB": opciones["B"] or "Figura B",
            "opcionC": opciones["C"] or "Figura C",
            "opcionD": opciones["D"] or "Figura D",
            "respuestaCorrecta": solucion[0],
            "solucion": solucion[1],
            "figura": figura,
        })
        if figura:
            anterior = figura.split()[-1] if " " in figura else figura
            # Guarda solo la imagen de esta pregunta para encadenar la siguiente.
            if png.is_file():
                anterior = f'<img src="{prefijo}/{numero}.png" alt="Ejercicio {numero}">'

    if len(ejercicios) != len(incluidos):
        errores.append(f"Se esperaban {len(incluidos)} ejercicios según la portada, y se han leído {len(ejercicios)}.")

    memoria = len(numeros_de(tramos, memoria=True)) - len(incluidos)
    salida = {"ejercicios": ejercicios, "errores": errores, "memoria_omitida": memoria}
    (destino / "ejercicios.json").write_text(json.dumps(salida, ensure_ascii=False), encoding="utf-8")
    print(json.dumps({"ok": True, "ejercicios": len(ejercicios), "errores": errores}, ensure_ascii=False))
    return 0 if ejercicios else 1


if __name__ == "__main__":
    sys.exit(main())
