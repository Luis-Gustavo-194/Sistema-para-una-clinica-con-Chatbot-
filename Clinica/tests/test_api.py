"""API del motor NLP (HU08 tarea 6, HU09/HU21 tarea 15).

Las pruebas que usan BETO necesitan el modelo entrenado en Clinica/modelo_beto
(python entrenamiento_beto.py); sin él se omiten. El catálogo se simula para no depender de MySQL."""

import json
import time
from pathlib import Path

import pytest
from fastapi.testclient import TestClient

import api_chatbot
from catalogo import Catalogo, Especialidad, Medico

CARPETA = Path(__file__).resolve().parent.parent
HAY_MODELO = (CARPETA / "modelo_beto" / "config.json").is_file()
requiere_modelo = pytest.mark.skipif(not HAY_MODELO, reason="Falta entrenar BETO (python entrenamiento_beto.py)")

CATALOGO = Catalogo(
    especialidades=(Especialidad(1, "Cardiología"), Especialidad(2, "Pediatría")),
    medicos=(Medico(1, "Ana", "Ríos", 1),),
)


@pytest.fixture(scope="module")
def cliente():
    api_chatbot.fuente_catalogo.lector = lambda: CATALOGO
    api_chatbot.fuente_catalogo.ttl = 0
    with TestClient(api_chatbot.app) as cliente:
        yield cliente


@requiere_modelo
def test_salud_informa_el_modelo_y_el_catalogo(cliente):
    respuesta = cliente.get("/salud")

    assert respuesta.status_code == 200
    cuerpo = respuesta.json()
    assert cuerpo["estado"] == "ok"
    assert len(cuerpo["intenciones"]) == 8
    assert cuerpo["catalogo"] == {"especialidades": 2, "medicos": 1, "error": None}


@requiere_modelo
def test_parse_devuelve_intencion_confianza_candidatas_y_entidades(cliente):
    respuesta = cliente.post("/nlp/parse", json={"texto": "Quiero una cita de cardiología con la Dra. Ríos mañana a las 10", "hoy": "2026-11-16"})

    assert respuesta.status_code == 200
    cuerpo = respuesta.json()
    assert cuerpo["intencion"] == "agendar_cita"
    assert 0.6 <= cuerpo["confianza"] <= 1
    assert len(cuerpo["candidatas"]) == 3
    assert [c["confianza"] for c in cuerpo["candidatas"]] == sorted((c["confianza"] for c in cuerpo["candidatas"]), reverse=True)
    assert cuerpo["entidades"] == {
        "especialidad": {"id": 1, "nombre": "Cardiología"},
        "medico": {"id": 1, "nombre": "Ana Ríos", "especialidad_id": 1},
        "fecha": "2026-11-17",
        "hora": "10:00",
        "dni": None,
    }


@requiere_modelo
@pytest.mark.parametrize("texto, intencion", [
    ("hola, buenas tardes", "saludo"),
    ("necesito cancelar mi cita", "cancelar_cita"),
    ("quiero cambiar mi cita para otro día", "reprogramar_cita"),
    ("¿qué especialidades tienen?", "consultar_especialidades"),
    ("muéstrame mi agenda de hoy", "consultar_agenda_medico"),
    ("gracias, hasta luego", "despedida"),
    ("quiero hablar con una persona de recepción", "derivar_recepcion"),
    ("recepcionista", "derivar_recepcion"),
    ("dirección de la clínica", "derivar_recepcion"),
])
def test_clasifica_las_intenciones(cliente, texto, intencion):
    cuerpo = cliente.post("/nlp/parse", json={"texto": texto}).json()

    assert cuerpo["intencion"] == intencion


@requiere_modelo
def test_texto_vacio_es_desconocido(cliente):
    cuerpo = cliente.post("/nlp/parse", json={"texto": "   "}).json()

    assert cuerpo["intencion"] == "desconocida"
    assert cuerpo["confianza"] == 0.0


@requiere_modelo
def test_responde_en_menos_de_3_segundos(cliente):
    """HU08: el asistente debe responder en menos de 3 segundos (p95 y máximo)."""
    division = json.loads((CARPETA / "resultados" / "division.json").read_text(encoding="utf-8"))
    nuevas = json.loads((CARPETA / "frases_nuevas.json").read_text(encoding="utf-8"))
    frases = ([f["texto"] for f in nuevas["frases"]] + [f["texto"] for f in division["prueba"]])[:50]

    tiempos = []
    for texto in frases:
        inicio = time.perf_counter()
        assert cliente.post("/nlp/parse", json={"texto": texto}).status_code == 200
        tiempos.append(time.perf_counter() - inicio)
    tiempos.sort()

    assert len(tiempos) == 50
    assert tiempos[int(0.95 * len(tiempos)) - 1] < 3
    assert tiempos[-1] < 3


def test_sin_modelo_las_entidades_siguen_funcionando(cliente, monkeypatch):
    monkeypatch.setitem(api_chatbot.estado, "modelo", None)
    monkeypatch.setitem(api_chatbot.estado, "error", "modelo no encontrado")

    assert cliente.get("/salud").status_code == 503
    assert cliente.post("/nlp/parse", json={"texto": "hola"}).status_code == 503

    respuesta = cliente.post("/nlp/entidades", json={"texto": "pediatría el viernes, dni 11111111", "hoy": "2026-11-16"})
    assert respuesta.status_code == 200
    assert respuesta.json()["entidades"] == {
        "especialidad": {"id": 2, "nombre": "Pediatría"},
        "medico": None,
        "fecha": "2026-11-20",
        "hora": None,
        "dni": "11111111",
    }


def test_valida_el_largo_del_mensaje(cliente):
    assert cliente.post("/nlp/entidades", json={"texto": "a" * 501}).status_code == 422
