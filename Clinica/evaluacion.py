"""Evaluación del motor NLP (HU09/HU21, tarea 17).

Compara el clasificador BETO afinado con el modelo anterior (TF-IDF + LinearSVC) sobre el mismo
20 % de prueba que nunca se usó para entrenar, y prueba frases nuevas (frases_nuevas.json):
- accuracy, precisión, recall y F1 por intención; promedios macro y ponderado;
- matriz de confusión;
- frases nuevas y frases fuera de dominio;
- análisis del umbral de confianza (cobertura y precisión por umbral);
- latencia de inferencia de BETO;
- exactitud del extractor de entidades en las frases nuevas.

Uso (desde Clinica/):  python evaluacion.py --nota "Iteración 1: ..."
Genera resultados/evaluacion.json y agrega un resumen a resultados/iteraciones.json.
"""

import argparse
import json
import statistics
import time
from datetime import date, datetime

import numpy as np
import torch
from sklearn.feature_extraction.text import TfidfVectorizer
from sklearn.metrics import accuracy_score, classification_report, confusion_matrix
from sklearn.svm import LinearSVC
from transformers import AutoModelForSequenceClassification, AutoTokenizer

from catalogo import Catalogo, FuenteCatalogo, leer_de_mysql
from corpus import CARPETA, cargar, dividir
from entidades import ExtractorEntidades
from preprocesamiento import limpiar_texto, normalizar_para_beto

RESULTADOS = CARPETA / "resultados"
UMBRALES = [round(u, 2) for u in np.arange(0.30, 0.951, 0.05)]
UMBRAL_ACEPTACION = 0.60


class Beto:
    def __init__(self, ruta):
        self.tokenizador = AutoTokenizer.from_pretrained(ruta)
        self.modelo = AutoModelForSequenceClassification.from_pretrained(ruta).eval()
        self.etiquetas = [self.modelo.config.id2label[i] for i in range(self.modelo.config.num_labels)]

    @torch.inference_mode()
    def probabilidades(self, textos: list[str]) -> np.ndarray:
        codificado = self.tokenizador([normalizar_para_beto(t) for t in textos], padding=True, truncation=True, max_length=64, return_tensors="pt")
        return torch.softmax(self.modelo(**codificado).logits, dim=-1).numpy()


def metricas(reales, predichas, etiquetas) -> dict:
    reporte = classification_report(reales, predichas, labels=etiquetas, output_dict=True, zero_division=0)
    return {
        "accuracy": round(accuracy_score(reales, predichas), 4),
        "macro": {k: round(v, 4) for k, v in reporte["macro avg"].items() if k != "support"},
        "ponderado": {k: round(v, 4) for k, v in reporte["weighted avg"].items() if k != "support"},
        "por_intencion": {
            e: {"precision": round(reporte[e]["precision"], 4), "recall": round(reporte[e]["recall"], 4), "f1": round(reporte[e]["f1-score"], 4), "soporte": int(reporte[e]["support"])}
            for e in etiquetas
        },
        "matriz_confusion": confusion_matrix(reales, predichas, labels=etiquetas).tolist(),
    }


def errores(textos, reales, predichas, confianzas=None) -> list[dict]:
    salida = []
    for i, (texto, real, predicha) in enumerate(zip(textos, reales, predichas)):
        if real != predicha:
            error = {"texto": texto, "real": real, "predicha": predicha}
            if confianzas is not None:
                error["confianza"] = round(float(confianzas[i]), 4)
            salida.append(error)
    return salida


def analisis_umbral(probabilidades: np.ndarray, reales: list[str], etiquetas: list[str], fuera: np.ndarray) -> list[dict]:
    """Para cada umbral: qué parte de las frases se acepta (cobertura), cuántas aceptadas son
    correctas (precisión) y qué parte de las frases fuera de dominio se rechaza."""
    confianza = probabilidades.max(axis=1)
    predichas = np.array(etiquetas)[probabilidades.argmax(axis=1)]
    correctas = predichas == np.array(reales)
    filas = []
    for umbral in UMBRALES:
        aceptadas = confianza >= umbral
        filas.append({
            "umbral": umbral,
            "cobertura": round(float(aceptadas.mean()), 4),
            "precision_aceptadas": round(float(correctas[aceptadas].mean()), 4) if aceptadas.any() else None,
            "fuera_de_dominio_rechazadas": round(float((fuera.max(axis=1) < umbral).mean()), 4),
        })
    return filas


def franja_aclaracion(probabilidades: np.ndarray, reales: list[str], etiquetas: list[str]) -> list[dict]:
    """Frases por debajo del 60 %: con qué umbral inferior la intención correcta sigue estando entre
    las 2 opciones de "¿Quisiste decir…?"."""
    confianza = probabilidades.max(axis=1)
    top2 = np.argsort(-probabilidades, axis=1)[:, :2]
    reales_id = np.array([etiquetas.index(r) for r in reales])
    filas = []
    for inferior in [0.20, 0.25, 0.30, 0.35, 0.40, 0.45, 0.50]:
        en_franja = (confianza >= inferior) & (confianza < UMBRAL_ACEPTACION)
        acierto_top2 = [(reales_id[i] in top2[i]) for i in np.where(en_franja)[0]]
        filas.append({"umbral_aclaracion": inferior, "frases_en_franja": int(en_franja.sum()), "correcta_entre_2_opciones": round(float(np.mean(acierto_top2)), 4) if acierto_top2 else None})
    return filas


def latencia(beto: Beto, textos: list[str]) -> dict:
    beto.probabilidades(textos[:3])  # calentamiento
    tiempos = []
    for texto in textos:
        inicio = time.perf_counter()
        beto.probabilidades([texto])
        tiempos.append((time.perf_counter() - inicio) * 1000)
    tiempos.sort()
    return {
        "frases": len(tiempos),
        "p50_ms": round(statistics.median(tiempos), 1),
        "p95_ms": round(tiempos[max(0, int(np.ceil(0.95 * len(tiempos))) - 1)], 1),
        "max_ms": round(tiempos[-1], 1),
        "hilos_cpu": torch.get_num_threads(),
    }


def evaluar_entidades(frases: list[dict], referencia: date) -> dict:
    try:
        catalogo = leer_de_mysql()
    except Exception:
        catalogo = Catalogo()
    extractor = ExtractorEntidades(FuenteCatalogo(lector=lambda: catalogo))
    por_tipo: dict[str, list[bool]] = {}
    fallos = []
    for frase in (f for f in frases if "entidades" in f):
        obtenidas = extractor.extraer(frase["texto"], referencia)["entidades"]
        valores = {k: (v["nombre"] if isinstance(v, dict) else v) for k, v in obtenidas.items() if v}
        for tipo in set(frase["entidades"]) | set(valores):
            acierto = frase["entidades"].get(tipo) == valores.get(tipo)
            por_tipo.setdefault(tipo, []).append(acierto)
            if not acierto:
                fallos.append({"texto": frase["texto"], "tipo": tipo, "esperado": frase["entidades"].get(tipo), "obtenido": valores.get(tipo)})
    total = [a for lista in por_tipo.values() for a in lista]
    return {
        "frases": sum(1 for f in frases if "entidades" in f),
        "entidades_esperadas": sum(len(f["entidades"]) for f in frases if "entidades" in f),
        "exactitud": round(float(np.mean(total)), 4) if total else None,
        "por_tipo": {t: {"aciertos": sum(v), "total": len(v)} for t, v in sorted(por_tipo.items())},
        "fallos": fallos,
    }


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--nota", default="", help="Descripción de la iteración (se guarda en iteraciones.json)")
    argumentos = parser.parse_args()

    textos, etiquetas, intenciones = cargar()
    division = dividir(textos, etiquetas)
    entrenamiento = division["entrenamiento"] + division["validacion"]  # el 80 %
    prueba = division["prueba"]
    x_prueba, y_prueba = [textos[i] for i in prueba], [etiquetas[i] for i in prueba]

    nuevas = json.loads((CARPETA / "frases_nuevas.json").read_text(encoding="utf-8"))
    x_nuevas, y_nuevas = [f["texto"] for f in nuevas["frases"]], [f["intencion"] for f in nuevas["frases"]]
    control = nuevas.get("control", [])
    x_control, y_control = [f["texto"] for f in control], [f["intencion"] for f in control]

    print("Evaluando BETO...")
    beto = Beto(CARPETA / "modelo_beto")
    etiquetas_beto = beto.etiquetas
    prob_prueba, prob_nuevas, prob_fuera = beto.probabilidades(x_prueba), beto.probabilidades(x_nuevas), beto.probabilidades(nuevas["fuera_de_dominio"])
    pred_beto = [etiquetas_beto[i] for i in prob_prueba.argmax(axis=1)]
    pred_beto_nuevas = [etiquetas_beto[i] for i in prob_nuevas.argmax(axis=1)]
    prob_control = beto.probabilidades(x_control) if x_control else np.zeros((0, len(etiquetas_beto)))
    pred_beto_control = [etiquetas_beto[i] for i in prob_control.argmax(axis=1)]

    print("Evaluando el modelo de comparación (TF-IDF + LinearSVC)...")
    procesar = lambda lista: [" ".join(limpiar_texto(t)) for t in lista]  # noqa: E731
    vectorizador = TfidfVectorizer()
    svc = LinearSVC().fit(vectorizador.fit_transform(procesar([textos[i] for i in entrenamiento])), [etiquetas[i] for i in entrenamiento])
    pred_svc = list(svc.predict(vectorizador.transform(procesar(x_prueba))))
    pred_svc_nuevas = list(svc.predict(vectorizador.transform(procesar(x_nuevas))))
    pred_svc_control = list(svc.predict(vectorizador.transform(procesar(x_control)))) if x_control else []

    print("Midiendo latencia y extractor de entidades...")
    resultado = {
        "fecha": datetime.now().isoformat(timespec="seconds"),
        "nota": argumentos.nota,
        "intenciones": intenciones,
        "frases": {"corpus": len(textos), "entrenamiento_80": len(entrenamiento), "prueba_20": len(prueba), "nuevas": len(x_nuevas), "control": len(x_control), "fuera_de_dominio": len(nuevas["fuera_de_dominio"])},
        "beto": {
            "prueba": metricas(y_prueba, pred_beto, intenciones),
            "errores_prueba": errores(x_prueba, y_prueba, pred_beto, prob_prueba.max(axis=1)),
            "nuevas": {"accuracy": round(accuracy_score(y_nuevas, pred_beto_nuevas), 4), "errores": errores(x_nuevas, y_nuevas, pred_beto_nuevas, prob_nuevas.max(axis=1))},
            "control": {"accuracy": round(accuracy_score(y_control, pred_beto_control), 4), "errores": errores(x_control, y_control, pred_beto_control, prob_control.max(axis=1))} if x_control else None,
            "confianza_fuera_de_dominio": [{"texto": t, "intencion": etiquetas_beto[int(p.argmax())], "confianza": round(float(p.max()), 4)} for t, p in zip(nuevas["fuera_de_dominio"], prob_fuera)],
            "umbral": analisis_umbral(np.vstack([prob_prueba, prob_nuevas]), y_prueba + y_nuevas, etiquetas_beto, prob_fuera),
            "franja_aclaracion": franja_aclaracion(np.vstack([prob_prueba, prob_nuevas]), y_prueba + y_nuevas, etiquetas_beto),
            "latencia": latencia(beto, x_prueba),
        },
        "linearsvc": {
            "prueba": metricas(y_prueba, pred_svc, intenciones),
            "errores_prueba": errores(x_prueba, y_prueba, pred_svc),
            "nuevas": {"accuracy": round(accuracy_score(y_nuevas, pred_svc_nuevas), 4), "errores": errores(x_nuevas, y_nuevas, pred_svc_nuevas)},
            "control": {"accuracy": round(accuracy_score(y_control, pred_svc_control), 4), "errores": errores(x_control, y_control, pred_svc_control)} if x_control else None,
        },
        "entidades_frases_nuevas": evaluar_entidades(nuevas["frases"], date.fromisoformat(nuevas["fecha_referencia"])),
    }

    RESULTADOS.mkdir(exist_ok=True)
    (RESULTADOS / "evaluacion.json").write_text(json.dumps(resultado, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    archivo_iteraciones = RESULTADOS / "iteraciones.json"
    iteraciones = json.loads(archivo_iteraciones.read_text(encoding="utf-8")) if archivo_iteraciones.exists() else []
    iteraciones.append({
        "fecha": resultado["fecha"],
        "nota": argumentos.nota,
        "frases_corpus": len(textos),
        "beto": {"accuracy": resultado["beto"]["prueba"]["accuracy"], "f1_macro": resultado["beto"]["prueba"]["macro"]["f1-score"], "accuracy_nuevas": resultado["beto"]["nuevas"]["accuracy"], "accuracy_control": (resultado["beto"]["control"] or {}).get("accuracy")},
        "linearsvc": {"accuracy": resultado["linearsvc"]["prueba"]["accuracy"], "f1_macro": resultado["linearsvc"]["prueba"]["macro"]["f1-score"], "accuracy_nuevas": resultado["linearsvc"]["nuevas"]["accuracy"], "accuracy_control": (resultado["linearsvc"]["control"] or {}).get("accuracy")},
    })
    archivo_iteraciones.write_text(json.dumps(iteraciones, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    b, s = resultado["beto"], resultado["linearsvc"]
    print(f"\nBETO      → accuracy {b['prueba']['accuracy']:.4f} | F1-macro {b['prueba']['macro']['f1-score']:.4f} | frases nuevas {b['nuevas']['accuracy']:.4f}")
    print(f"LinearSVC → accuracy {s['prueba']['accuracy']:.4f} | F1-macro {s['prueba']['macro']['f1-score']:.4f} | frases nuevas {s['nuevas']['accuracy']:.4f}")
    if x_control:
        print(f"Control   → BETO {b['control']['accuracy']:.4f} | LinearSVC {s['control']['accuracy']:.4f} ({len(x_control)} frases nunca usadas para ajustar)")
        print("Errores BETO (control):", json.dumps(b["control"]["errores"], ensure_ascii=False))
    print(f"Latencia BETO: p50 {b['latencia']['p50_ms']} ms | p95 {b['latencia']['p95_ms']} ms")
    print(f"Entidades en frases nuevas: exactitud {resultado['entidades_frases_nuevas']['exactitud']}")
    print("Errores BETO (prueba):", json.dumps(b["errores_prueba"], ensure_ascii=False))
    print("Errores BETO (nuevas):", json.dumps(b["nuevas"]["errores"], ensure_ascii=False))


if __name__ == "__main__":
    main()
