"""Fine-tuning de BETO para clasificar la intención del paciente (HU09, tarea 10).

Modelo base: dccuchile/bert-base-spanish-wwm-cased (BERT-Base entrenado en español).
Sobre él se agrega una capa de clasificación (8 intenciones) y se ajusta todo el modelo con el
corpus de dataset.json.

Uso (desde Clinica/):  python entrenamiento_beto.py  [--nueva-division]
(por defecto conserva las frases de prueba de resultados/division.json; ver corpus.py)
Genera:
- modelo_beto/                  modelo afinado, tokenizador y etiquetas (no se versiona; ver subir_modelo.py)
- resultados/division.json      frases de entrenamiento, validación y prueba
- resultados/entrenamiento.json hiperparámetros, pérdida y F1 de validación por época
"""

import copy
import json
import random
import sys
import time
from datetime import datetime
from pathlib import Path

import numpy as np
import torch
import transformers
from sklearn.metrics import f1_score
from torch.utils.data import DataLoader
from transformers import AutoModelForSequenceClassification, AutoTokenizer, get_linear_schedule_with_warmup

from corpus import CARPETA, SEMILLA, cargar, dividir
from preprocesamiento import normalizar_para_beto

MODELO_BASE = "dccuchile/bert-base-spanish-wwm-cased"
SALIDA = CARPETA / "modelo_beto"
RESULTADOS = CARPETA / "resultados"

HIPERPARAMETROS = {
    "tasa_aprendizaje": 3e-5,
    "tamano_lote": 16,
    "max_longitud": 64,
    "epocas_maximas": 10,
    "paciencia": 3,  # épocas sin mejorar el F1-macro de validación antes de detenerse
    "decaimiento_pesos": 0.01,
    "proporcion_calentamiento": 0.10,
}


def fijar_semillas(semilla: int) -> None:
    random.seed(semilla)
    np.random.seed(semilla)
    torch.manual_seed(semilla)
    transformers.set_seed(semilla)


def lotes(textos, ids, tokenizador, tamano, mezclar):
    pares = list(zip(textos, ids))

    def unir(lote):
        frases, etiquetas = zip(*lote)
        codificado = tokenizador(list(frases), padding=True, truncation=True, max_length=HIPERPARAMETROS["max_longitud"], return_tensors="pt")
        codificado["labels"] = torch.tensor(etiquetas)
        return codificado

    generador = torch.Generator().manual_seed(SEMILLA)
    return DataLoader(pares, batch_size=tamano, shuffle=mezclar, collate_fn=unir, generator=generador)


@torch.inference_mode()
def predecir(modelo, cargador, dispositivo) -> list[int]:
    modelo.eval()
    predicciones = []
    for lote in cargador:
        lote = {k: v.to(dispositivo) for k, v in lote.items() if k != "labels"}
        predicciones.extend(modelo(**lote).logits.argmax(dim=-1).tolist())
    return predicciones


def main() -> None:
    fijar_semillas(SEMILLA)
    dispositivo = torch.device("cuda" if torch.cuda.is_available() else "cpu")

    textos, etiquetas, intenciones = cargar()
    division = dividir(textos, etiquetas, nueva="--nueva-division" in sys.argv)
    textos = [normalizar_para_beto(t) for t in textos]
    etiqueta_a_id = {e: i for i, e in enumerate(intenciones)}
    ids = [etiqueta_a_id[e] for e in etiquetas]

    def subconjunto(nombre):
        return [textos[i] for i in division[nombre]], [ids[i] for i in division[nombre]]

    (x_ent, y_ent), (x_val, y_val) = subconjunto("entrenamiento"), subconjunto("validacion")
    print(f"Frases: {len(textos)} | entrenamiento {len(x_ent)} | validación {len(x_val)} | prueba {len(division['prueba'])}")
    print(f"Dispositivo: {dispositivo}. Descargando/cargando {MODELO_BASE}...")

    tokenizador = AutoTokenizer.from_pretrained(MODELO_BASE)
    modelo = AutoModelForSequenceClassification.from_pretrained(
        MODELO_BASE,
        num_labels=len(intenciones),
        id2label=dict(enumerate(intenciones)),
        label2id=etiqueta_a_id,
    ).to(dispositivo)

    h = HIPERPARAMETROS
    cargador_ent = lotes(x_ent, y_ent, tokenizador, h["tamano_lote"], mezclar=True)
    cargador_val = lotes(x_val, y_val, tokenizador, 64, mezclar=False)

    sin_decaimiento = ("bias", "LayerNorm.weight")
    grupos = [
        {"params": [p for n, p in modelo.named_parameters() if not any(s in n for s in sin_decaimiento)], "weight_decay": h["decaimiento_pesos"]},
        {"params": [p for n, p in modelo.named_parameters() if any(s in n for s in sin_decaimiento)], "weight_decay": 0.0},
    ]
    optimizador = torch.optim.AdamW(grupos, lr=h["tasa_aprendizaje"])
    pasos_totales = len(cargador_ent) * h["epocas_maximas"]
    planificador = get_linear_schedule_with_warmup(optimizador, int(pasos_totales * h["proporcion_calentamiento"]), pasos_totales)

    historial, mejor_f1, mejor_estado, mejor_epoca, sin_mejora = [], -1.0, None, 0, 0
    inicio = time.perf_counter()

    for epoca in range(1, h["epocas_maximas"] + 1):
        modelo.train()
        perdida_total = 0.0
        for lote in cargador_ent:
            lote = {k: v.to(dispositivo) for k, v in lote.items()}
            salida = modelo(**lote)
            salida.loss.backward()
            torch.nn.utils.clip_grad_norm_(modelo.parameters(), 1.0)
            optimizador.step()
            planificador.step()
            optimizador.zero_grad()
            perdida_total += salida.loss.item()

        perdida = perdida_total / len(cargador_ent)
        predichas = predecir(modelo, cargador_val, dispositivo)
        f1 = f1_score(y_val, predichas, average="macro")
        exactitud = float(np.mean(np.array(predichas) == np.array(y_val)))
        historial.append({"epoca": epoca, "perdida_entrenamiento": round(perdida, 4), "f1_macro_validacion": round(f1, 4), "accuracy_validacion": round(exactitud, 4)})
        print(f"Época {epoca}: pérdida {perdida:.4f} | F1-macro validación {f1:.4f} | accuracy validación {exactitud:.4f}")

        if f1 > mejor_f1:
            mejor_f1, mejor_epoca, sin_mejora = f1, epoca, 0
            mejor_estado = copy.deepcopy(modelo.state_dict())
        else:
            sin_mejora += 1
            if sin_mejora >= h["paciencia"]:
                print(f"Parada temprana: {h['paciencia']} épocas sin mejorar.")
                break

    duracion = time.perf_counter() - inicio
    modelo.load_state_dict(mejor_estado)
    modelo.save_pretrained(SALIDA)
    tokenizador.save_pretrained(SALIDA)

    RESULTADOS.mkdir(exist_ok=True)
    (RESULTADOS / "division.json").write_text(json.dumps({
        "semilla": SEMILLA,
        "tamanos": {k: len(v) for k, v in division.items()},
        **{k: [{"texto": textos[i], "intencion": etiquetas[i]} for i in v] for k, v in division.items()},
    }, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    (RESULTADOS / "entrenamiento.json").write_text(json.dumps({
        "fecha": datetime.now().isoformat(timespec="seconds"),
        "modelo_base": MODELO_BASE,
        "intenciones": intenciones,
        "hiperparametros": h,
        "dispositivo": str(dispositivo),
        "versiones": {"torch": torch.__version__, "transformers": transformers.__version__},
        "frases": {"total": len(textos), **{k: len(v) for k, v in division.items()}},
        "mejor_epoca": mejor_epoca,
        "mejor_f1_macro_validacion": round(mejor_f1, 4),
        "duracion_segundos": round(duracion, 1),
        "historial": historial,
    }, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")

    print(f"Listo en {duracion / 60:.1f} min. Mejor época: {mejor_epoca} (F1-macro validación {mejor_f1:.4f}). Modelo en {SALIDA}")


if __name__ == "__main__":
    main()
