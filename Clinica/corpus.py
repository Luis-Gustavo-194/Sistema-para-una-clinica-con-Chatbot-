"""Lectura del corpus (dataset.json) y división en entrenamiento, validación y prueba.

La división es estratificada y con semilla fija para que entrenamiento_beto.py y evaluacion.py
usen exactamente las mismas frases de prueba:
- 20 % prueba (no se toca hasta la evaluación final),
- del 80 % restante, un 10 % es validación (parada temprana) y el resto entrenamiento.

Las frases de prueba quedan guardadas en resultados/division.json. En las iteraciones siguientes
(tarea 13) se conservan las mismas y las frases nuevas del corpus van solo a entrenamiento y
validación, para que las métricas de cada iteración sean comparables.
"""

import json
from pathlib import Path

CARPETA = Path(__file__).resolve().parent
SEMILLA = 42
PROPORCION_PRUEBA = 0.20
PROPORCION_VALIDACION = 0.10


def cargar(ruta: Path = CARPETA / "dataset.json") -> tuple[list[str], list[str], list[str]]:
    """Devuelve (textos, etiquetas, intenciones en el orden del archivo)."""
    datos = json.loads(Path(ruta).read_text(encoding="utf-8"))
    textos, etiquetas = [], []
    for intencion in datos["intenciones"]:
        for ejemplo in intencion["ejemplos"]:
            textos.append(ejemplo["texto"])
            etiquetas.append(intencion["etiqueta"])
    return textos, etiquetas, [i["etiqueta"] for i in datos["intenciones"]]


def prueba_fija() -> set[tuple[str, str]] | None:
    """Frases (texto, intención) de prueba de una división anterior, si existe."""
    archivo = CARPETA / "resultados" / "division.json"
    if not archivo.exists():
        return None
    return {(f["texto"], f["intencion"]) for f in json.loads(archivo.read_text(encoding="utf-8"))["prueba"]}


def dividir(textos: list[str], etiquetas: list[str], nueva: bool = False) -> dict[str, list[int]]:
    """Índices de entrenamiento, validación y prueba (estratificados por intención).
    Con nueva=True se ignora la división guardada y se sortea otra."""
    from sklearn.model_selection import train_test_split

    indices = list(range(len(etiquetas)))
    fija = None if nueva else prueba_fija()
    if fija:
        prueba = [i for i in indices if (textos[i], etiquetas[i]) in fija]
        resto = [i for i in indices if (textos[i], etiquetas[i]) not in fija]
    else:
        resto, prueba = train_test_split(indices, test_size=PROPORCION_PRUEBA, stratify=etiquetas, random_state=SEMILLA)
    entrenamiento, validacion = train_test_split(
        resto, test_size=PROPORCION_VALIDACION, stratify=[etiquetas[i] for i in resto], random_state=SEMILLA
    )
    return {"entrenamiento": sorted(entrenamiento), "validacion": sorted(validacion), "prueba": sorted(prueba)}
