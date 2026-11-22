"""Preprocesamiento del texto (tarea 9).

Hay tres líneas de procesamiento, una por cada consumidor del texto:

- normalizar_para_beto: entrada del clasificador BETO. Se toca lo mínimo: BETO es un modelo
  "cased" que aprendió con mayúsculas, tildes y palabras vacías, y estas aportan contexto
  ("ya no quiero la cita" frente a "quiero la cita").
- normalizar_con_mapa: entrada del extractor de entidades. Pasa a minúsculas y quita tildes y
  signos, guardando para cada carácter su posición en el texto original, de modo que las
  entidades se puedan ubicar en el mensaje que escribió el paciente.
- limpiar_texto: solo para el modelo de comparación (TF-IDF + LinearSVC) de evaluacion.py.
  Quita palabras vacías y signos y lematiza con spaCy.
"""

import re
import unicodedata

_ESPACIOS = re.compile(r"\s+")

# Caracteres que se conservan al normalizar: forman horas (10:30) y fechas (20/11, 20-11)
_PERMITIDOS = set("abcdefghijklmnopqrstuvwxyz0123456789:/-")

_nlp_comparacion = None


def normalizar_para_beto(texto: str) -> str:
    """Quita los espacios sobrantes y conserva mayúsculas, tildes, signos y palabras vacías."""
    return _ESPACIOS.sub(" ", texto).strip()


def _caracter_normalizado(caracter: str) -> str:
    """Un carácter en minúscula y sin tilde ("Ñ" → "n"). Lo que no es letra, número o separador
    de fecha u hora se vuelve espacio."""
    base = unicodedata.normalize("NFKD", caracter.lower())
    base = "".join(c for c in base if not unicodedata.combining(c))
    if len(base) == 1 and base in _PERMITIDOS:
        return base
    return " "


def normalizar_con_mapa(texto: str) -> tuple[str, list[int]]:
    """Normaliza como app/Chatbot/NormalizadorTexto.php (minúsculas, sin tildes ni signos y un
    solo espacio entre palabras) y devuelve también, para cada carácter del resultado, su
    índice en el texto original."""
    salida: list[str] = []
    mapa: list[int] = []
    for indice, caracter in enumerate(texto):
        normalizado = _caracter_normalizado(caracter)
        if normalizado == " ":
            if salida and salida[-1] != " ":
                salida.append(" ")
                mapa.append(indice)
            continue
        salida.append(normalizado)
        mapa.append(indice)

    if salida and salida[-1] == " ":
        salida.pop()
        mapa.pop()

    return "".join(salida), mapa


def normalizar(texto: str) -> str:
    """Texto en minúsculas, sin tildes ni signos y con un solo espacio entre palabras."""
    return normalizar_con_mapa(texto)[0]


def limpiar_texto(texto_usuario: str) -> list[str]:
    """Lemas en minúscula sin palabras vacías ni signos (solo para el modelo de comparación)."""
    global _nlp_comparacion
    if _nlp_comparacion is None:
        import spacy

        _nlp_comparacion = spacy.load("es_core_news_sm")

    documento = _nlp_comparacion(texto_usuario)
    return [palabra.lemma_.lower() for palabra in documento if not palabra.is_stop and not palabra.is_punct]
