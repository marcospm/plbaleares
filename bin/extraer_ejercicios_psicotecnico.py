# Lee un simulacro psicotécnico en PDF y escribe los ejercicios en JSON.
# Uso: extraer_ejercicios_psicotecnico.py entrada.pdf carpeta_destino prefijo_url

import json
import re
import sys
from pathlib import Path

import fitz


def tipo_de(numero):
    if numero <= 14:
        return "memoria"
    if numero <= 28:
        return "verbal"
    if numero <= 42:
        return "numerico"
    if numero <= 56:
        return "abstracto"
    if numero <= 70:
        return "espacial"
    return "atencion"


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
            if s in ("A", "B", "C", "D"):
                opcion = s
                preguntas[actual]["opciones"][s] = ""
            elif opcion:
                previa = preguntas[actual]["opciones"][opcion]
                preguntas[actual]["opciones"][opcion] = (previa + " " + s).strip()
            else:
                preguntas[actual]["enunciado"].append(s)
        indice += 1
    return preguntas


def leer_soluciones(texto):
    soluciones = {}
    for coincidencia in re.finditer(
        r"(?m)^(\d+)\.\s+([A-D])\s+[—–\-]\s+(.+?)(?=\n\d+\.\s+[A-D]\s+[—–\-]|\n★|\n===== PAGE|\Z)",
        texto,
        re.S,
    ):
        soluciones[int(coincidencia.group(1))] = (
            coincidencia.group(2),
            re.sub(r"\s+", " ", coincidencia.group(3)).strip(),
        )
    return soluciones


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
        if "LÁMINA DE MEMORIA" in texto_pagina or "SOLUCIONES" in texto_pagina:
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


def lleva_dibujo(pagina, y0, y1, opciones_vacias):
    if opciones_vacias:
        return True
    for dibujo in pagina.get_drawings():
        recta = fitz.Rect(dibujo["rect"])
        if recta.width > 220 or recta.height < 16 or recta.width < 16:
            continue
        if y0 - 4 <= recta.y0 and recta.y1 <= y1 + 4:
            return True
    for info in pagina.get_image_info():
        recta = fitz.Rect(info["bbox"])
        if recta.height < 20 or recta.y0 < 85:
            continue
        if y0 - 4 <= recta.y0 and recta.y1 <= y1 + 4:
            return True
    return False


def limite_de_pregunta(pagina, encontradas, numero, y):
    y1 = pagina.rect.height - 36
    for otro in range(numero + 1, 85):
        if otro in encontradas and encontradas[otro][0] == pagina.number:
            y1 = encontradas[otro][1] - 6
            break
    return y1


def recortar(doc, encontradas, destino, numero):
    if numero not in encontradas:
        return False
    indice, y = encontradas[numero]
    pagina = doc[indice]
    y1 = pagina.rect.height - 36
    for otro in range(numero + 1, 85):
        if otro in encontradas and encontradas[otro][0] == indice:
            y1 = encontradas[otro][1] - 6
            break
    recorte = fitz.Rect(28, max(90, y - 8), pagina.rect.width - 24, y1)
    if recorte.height < 20:
        return False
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
    marca = texto.find("★S O L U C I O N E S")
    if marca < 0:
        marca = texto.find("SOLUCIONES")
    if marca < 0:
        print(json.dumps({"error": "El PDF no trae la hoja de soluciones."}))
        return 1

    preguntas = leer_preguntas(texto[:marca])
    soluciones = leer_soluciones(texto[marca:])
    sitios = posiciones(documento)
    for numero in range(1, 85):
        pregunta = preguntas.get(numero)
        if not pregunta or numero not in sitios:
            continue
        indice, y = sitios[numero]
        pagina = documento[indice]
        vacias = any(not pregunta["opciones"][letra] for letra in "ABCD")
        if lleva_dibujo(pagina, y, limite_de_pregunta(pagina, sitios, numero, y), vacias):
            recortar(documento, sitios, destino, numero)

    ejercicios = []
    errores = []
    anterior = ""
    for numero in range(1, 85):
        # La lámina de memoria no sirve para el test online: se sube como PDF aparte.
        if tipo_de(numero) == "memoria":
            continue
        pregunta = preguntas.get(numero)
        solucion = soluciones.get(numero)
        if not pregunta or not solucion:
            errores.append(f"No se ha podido leer la pregunta {numero}.")
            continue
        enunciado = re.sub(r"\s+", " ", " ".join(pregunta["enunciado"])).strip()
        opciones = pregunta["opciones"]
        figura = ""
        png = destino / f"{numero}.png"
        if png.is_file():
            figura = f'<img src="{prefijo}/{numero}.png" alt="Ejercicio {numero}">'
        if re.search(r"mism[oa]", enunciado, re.I) and anterior:
            figura = anterior + (" " + figura if figura else "")
        if not figura and any(not opciones[letra] for letra in "ABCD"):
            errores.append(f"La pregunta {numero} tiene un dibujo que no se ha podido recortar.")
        ejercicios.append({
            "numero": numero,
            "tipo": tipo_de(numero),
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

    if len(ejercicios) != 70:
        errores.append(f"Se esperaban 70 ejercicios, sin la memoria visual, y se han leído {len(ejercicios)}.")

    salida = {"ejercicios": ejercicios, "errores": errores}
    (destino / "ejercicios.json").write_text(json.dumps(salida, ensure_ascii=False), encoding="utf-8")
    print(json.dumps({"ok": True, "ejercicios": len(ejercicios), "errores": errores}, ensure_ascii=False))
    return 0 if ejercicios else 1


if __name__ == "__main__":
    sys.exit(main())
