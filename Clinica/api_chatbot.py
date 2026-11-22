"""Motor NLP del asistente virtual (FastAPI).

- POST /nlp/parse      intención (BETO afinado), confianza, candidatas y entidades del mensaje.
- POST /nlp/entidades  solo las entidades (mensajes dentro de un flujo: no hace falta BETO).
- GET  /salud          estado del servicio (healthcheck de Railway y de `php artisan chatbot:salud`).

El umbral de confianza no vive aquí: Laravel (config/chatbot.php) decide con la probabilidad si
acepta la intención, pregunta "¿Quisiste decir…?" con las candidatas o no la entiende.

Variables de entorno (ver .env.example): BETO_MODELO (carpeta local o repositorio de Hugging
Face), HF_TOKEN, DB_* y CATALOGO_TTL.

Uso (desde Clinica/):  uvicorn api_chatbot:app --port 8001
"""

import logging
import os
import time
from contextlib import asynccontextmanager
from datetime import date
from pathlib import Path

import torch
from fastapi import FastAPI, HTTPException
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field

import configuracion  # noqa: F401  (carga Clinica/.env)
from catalogo import FuenteCatalogo
from entidades import ExtractorEntidades
from preprocesamiento import normalizar_para_beto

# Cuántas intenciones probables se devuelven para la aclaración
CANTIDAD_CANDIDATAS = 3
MAX_LONGITUD = 64

registro = logging.getLogger("motor_nlp")
fuente_catalogo = FuenteCatalogo()
extractor = ExtractorEntidades(fuente_catalogo)
estado = {"modelo": None, "tokenizador": None, "etiquetas": [], "error": None, "origen": None}


def ruta_modelo() -> str:
    """BETO_MODELO puede ser una carpeta (relativa a Clinica/) o un repositorio del Hub."""
    valor = os.getenv("BETO_MODELO", "modelo_beto")
    local = Path(__file__).resolve().parent / valor
    return str(local) if local.is_dir() else valor


def cargar_modelo() -> None:
    from transformers import AutoModelForSequenceClassification, AutoTokenizer

    origen = ruta_modelo()
    token = os.getenv("HF_TOKEN") or None
    try:
        tokenizador = AutoTokenizer.from_pretrained(origen, token=token)
        modelo = AutoModelForSequenceClassification.from_pretrained(origen, token=token).eval()
    except Exception as error:  # sin modelo el servicio responde 503 y Laravel muestra su menú
        estado["error"] = f"No se pudo cargar el modelo '{origen}': {type(error).__name__}: {error}"
        registro.error(estado["error"])
        return

    estado.update(
        modelo=modelo,
        tokenizador=tokenizador,
        etiquetas=[modelo.config.id2label[i] for i in range(modelo.config.num_labels)],
        origen=origen,
        error=None,
    )
    clasificar("hola, quiero una cita")  # calentamiento: la primera inferencia es más lenta


@asynccontextmanager
async def ciclo_de_vida(_: FastAPI):
    print("Cargando el modelo BETO...")
    cargar_modelo()
    fuente_catalogo.obtener()
    print("¡Modelo cargado!" if estado["modelo"] else estado["error"])
    yield


app = FastAPI(title="Motor NLP - Citas Médicas (BETO)", lifespan=ciclo_de_vida)


class Mensaje(BaseModel):
    texto: str = Field(max_length=500)
    # Fecha de "hoy" según Laravel (zona horaria de la clínica) para resolver "mañana", "el viernes"...
    hoy: date | None = None


@torch.inference_mode()
def clasificar(texto: str) -> list[dict]:
    """Probabilidad de cada intención (softmax), de mayor a menor."""
    codificado = estado["tokenizador"]([normalizar_para_beto(texto)], truncation=True, max_length=MAX_LONGITUD, return_tensors="pt")
    probabilidades = torch.softmax(estado["modelo"](**codificado).logits[0], dim=-1)
    orden = torch.argsort(probabilidades, descending=True).tolist()
    return [{"intencion": estado["etiquetas"][i], "confianza": round(float(probabilidades[i]), 4)} for i in orden]


def exigir_modelo() -> None:
    if estado["modelo"] is None:
        raise HTTPException(status_code=503, detail=estado["error"] or "El modelo aún no está cargado.")


@app.get("/salud")
def salud():
    cuerpo = {
        "estado": "ok" if estado["modelo"] else "sin_modelo",
        "modelo": estado["origen"],
        "intenciones": estado["etiquetas"],
        "catalogo": fuente_catalogo.estado(),
        "error": estado["error"],
    }
    return JSONResponse(cuerpo, status_code=200 if estado["modelo"] else 503)


@app.post("/nlp/parse")
def parse(mensaje: Mensaje):
    exigir_modelo()
    inicio = time.perf_counter()
    hoy = mensaje.hoy or date.today()

    extraccion = extractor.extraer(mensaje.texto, hoy)
    if not normalizar_para_beto(mensaje.texto):
        return {"texto": mensaje.texto, "intencion": "desconocida", "confianza": 0.0, "candidatas": [], **extraccion, "tiempo_ms": 0.0}

    candidatas = clasificar(mensaje.texto)
    return {
        "texto": mensaje.texto,
        "intencion": candidatas[0]["intencion"],
        "confianza": candidatas[0]["confianza"],
        "candidatas": candidatas[:CANTIDAD_CANDIDATAS],
        **extraccion,
        "tiempo_ms": round((time.perf_counter() - inicio) * 1000, 1),
    }


@app.post("/nlp/entidades")
def solo_entidades(mensaje: Mensaje):
    inicio = time.perf_counter()
    extraccion = extractor.extraer(mensaje.texto, mensaje.hoy or date.today())
    return {"texto": mensaje.texto, **extraccion, "tiempo_ms": round((time.perf_counter() - inicio) * 1000, 1)}
