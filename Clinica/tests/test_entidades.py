"""Extractor de entidades (HU21). Mismos casos que tests/Unit/Chatbot/Resolutor*Test.php de Laravel.
"Hoy" es el lunes 16/11/2026."""

from datetime import date

import pytest

from catalogo import Catalogo, Especialidad, FuenteCatalogo, Medico
from entidades import ExtractorEntidades, resolver_fecha, resolver_hora
from preprocesamiento import normalizar, normalizar_con_mapa

HOY = date(2026, 11, 16)

CATALOGO = Catalogo(
    especialidades=(Especialidad(1, "Cardiología"), Especialidad(2, "Pediatría")),
    medicos=(Medico(1, "Ana", "Ríos", 1), Medico(2, "Luis", "Paz", 2)),
)


@pytest.fixture
def extractor():
    return ExtractorEntidades(FuenteCatalogo(lector=lambda: CATALOGO))


def fecha(texto):
    resultado = resolver_fecha(normalizar(texto), HOY)
    return resultado[0] if resultado else None


def hora(texto):
    resultado = resolver_hora(normalizar(texto))
    return resultado[0] if resultado else None


@pytest.mark.parametrize("texto, esperada", [
    ("¿Hay cita para hoy?", "2026-11-16"),
    ("quiero una cita mañana", "2026-11-17"),
    ("Mañana a las 10", "2026-11-17"),
    ("pasado mañana por favor", "2026-11-18"),
    ("el viernes", "2026-11-20"),
    ("el próximo lunes", "2026-11-23"),
    ("el miercoles a las 3", "2026-11-18"),
    ("en 3 días", "2026-11-19"),
    ("dentro de dos dias", "2026-11-18"),
    ("la próxima semana", "2026-11-23"),
    ("el 20/11", "2026-11-20"),
    ("20-11-2026", "2026-11-20"),
    ("5/12/26", "2026-12-05"),
    ("el 5/1", "2027-01-05"),
    ("el 15 de diciembre", "2026-12-15"),
    ("3 de marzo de 2027", "2027-03-03"),
    ("10 de febrero", "2027-02-10"),
    ("el día 28", "2026-11-28"),
    ("el 10", "2026-12-10"),
])
def test_resuelve_fechas(texto, esperada):
    assert fecha(texto) == esperada


@pytest.mark.parametrize("texto", ["en la mañana", "a las 10 de la mañana", "el 31/02", "1", "a las 10:30", "11111111", "quiero una cita de cardiología"])
def test_no_inventa_fechas(texto):
    assert fecha(texto) is None


@pytest.mark.parametrize("texto, esperada", [
    ("mañana 10:30", "10:30"),
    ("a las 3:15 pm", "15:15"),
    ("3 pm", "15:00"),
    ("10am", "10:00"),
    ("4 p.m.", "16:00"),
    ("a las 10", "10:00"),
    ("a las 4", "16:00"),
    ("a las 10 y media", "10:30"),
    ("a las 9 y cuarto", "09:15"),
    ("a las once", "11:00"),
    ("a la una", "13:00"),
    ("11 de la mañana", "11:00"),
    ("a las 5 de la tarde", "17:00"),
    ("12 am", "00:00"),
    ("al mediodía", "12:00"),
])
def test_resuelve_horas(texto, esperada):
    assert hora(texto) == esperada


@pytest.mark.parametrize("texto", ["1", "11111111", "el 20/11", "el 20", "25:00", "quiero una cita mañana"])
def test_no_inventa_horas(texto):
    assert hora(texto) is None


def test_la_normalizacion_conserva_la_posicion_en_el_texto_original():
    texto = "¡Mañana,  con la Dra. Ríos!"
    normalizado, mapa = normalizar_con_mapa(texto)

    assert normalizado == "manana con la dra rios"
    inicio = normalizado.index("rios")
    assert texto[mapa[inicio]:mapa[inicio + 3] + 1] == "Ríos"


def test_frase_completa(extractor):
    texto = "Quiero cita de cardiología con la Dra. Ríos mañana a las 10, mi DNI es 11111111"
    resultado = extractor.extraer(texto, HOY)

    assert resultado["entidades"] == {
        "especialidad": {"id": 1, "nombre": "Cardiología"},
        "medico": {"id": 1, "nombre": "Ana Ríos", "especialidad_id": 1},
        "fecha": "2026-11-17",
        "hora": "10:00",
        "dni": "11111111",
    }
    # Cada span apunta al texto que escribió el paciente
    assert {s["tipo"]: s["texto"] for s in resultado["spans"]} == {
        "especialidad": "cardiología",
        "medico": "Dra. Ríos",
        "fecha": "mañana",
        "hora": "a las 10",
        "dni": "11111111",
    }


@pytest.mark.parametrize("texto, esperada", [
    ("cardio", 1),
    ("CARDIOLOGIA", 1),
    ("necesito un pediatra", 2),
    ("me derivaron al cardiólogo", 1),
    ("quiero una cita", None),
    ("cardiología o pediatría", None),  # dos especialidades con el mismo puntaje: no se elige
])
def test_especialidad(extractor, texto, esperada):
    especialidad = extractor.extraer(texto, HOY)["entidades"]["especialidad"]
    assert (especialidad["id"] if especialidad else None) == esperada


def test_sinonimos_de_especialidades_del_catalogo():
    catalogo = Catalogo(especialidades=(Especialidad(6, "Odontología"), Especialidad(3, "Medicina General")))
    extractor = ExtractorEntidades(FuenteCatalogo(lector=lambda: catalogo))

    assert extractor.extraer("necesito ir al dentista", HOY)["entidades"]["especialidad"]["id"] == 6
    assert extractor.extraer("cita con el médico general", HOY)["entidades"]["especialidad"]["id"] == 3
    # "piel" es sinónimo de Dermatología, que no está en este catálogo
    assert extractor.extraer("tengo un problema en la piel", HOY)["entidades"]["especialidad"] is None


def test_especialidad_con_prefijo_ambiguo_no_se_elige():
    catalogo = Catalogo(especialidades=(Especialidad(1, "Medicina General"), Especialidad(2, "Medicina Interna")))
    extractor = ExtractorEntidades(FuenteCatalogo(lector=lambda: catalogo))

    assert extractor.extraer("una cita de medicina", HOY)["entidades"]["especialidad"] is None
    assert extractor.extraer("una cita de medicina general", HOY)["entidades"]["especialidad"]["id"] == 1


@pytest.mark.parametrize("texto, esperado", [
    ("con la doctora rios", 1),
    ("con el Dr. Luis Paz", 2),
    ("quiero paz y una cita de pediatría", None),  # sin título no se asume que es un apellido
    ("con el doctor de turno", None),
])
def test_medico(extractor, texto, esperado):
    medico = extractor.extraer(texto, HOY)["entidades"]["medico"]
    assert (medico["id"] if medico else None) == esperado


@pytest.mark.parametrize("texto, esperado", [
    ("mi dni es 70123456", "70123456"),
    ("dni:70123456", "70123456"),
    ("70.123.456", "70123456"),
    ("mi celular es 987654321", None),
    ("123", None),
])
def test_dni(extractor, texto, esperado):
    assert extractor.extraer(texto, HOY)["entidades"]["dni"] == esperado


def test_el_catalogo_se_relee_cuando_cambia(extractor):
    catalogos = iter([CATALOGO, Catalogo(especialidades=(Especialidad(3, "Dermatología"),))])
    fuente = FuenteCatalogo(ttl=0, lector=lambda: next(catalogos))
    extractor = ExtractorEntidades(fuente)

    assert extractor.extraer("cardiologia", HOY)["entidades"]["especialidad"]["id"] == 1
    assert extractor.extraer("dermatologia", HOY)["entidades"]["especialidad"]["id"] == 3


def test_si_la_base_falla_se_conserva_el_ultimo_catalogo():
    llamadas = {"n": 0}

    def lector():
        llamadas["n"] += 1
        if llamadas["n"] > 1:
            raise ConnectionError("MySQL apagado")
        return CATALOGO

    fuente = FuenteCatalogo(ttl=0, lector=lector)
    assert len(fuente.obtener().especialidades) == 2
    assert len(fuente.obtener().especialidades) == 2
    assert "MySQL apagado" in fuente.estado()["error"]
