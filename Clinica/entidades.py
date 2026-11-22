"""Extractor de entidades del mensaje (HU21, tareas 18 y 19).

Entidades: especialidad, médico, fecha, hora y DNI.

- Especialidad, médico y DNI: spaCy EntityRuler. Los patrones se generan con el diccionario de
  especialidades y médicos activos de la base de datos (catalogo.py) y se regeneran cuando el
  catálogo cambia.
- Fecha y hora: expresiones regulares para formatos fijos y fechas relativas ("mañana", "el
  viernes", "en 3 días"), convertidas a ISO (Y-m-d) y a H:i. Es un port de
  app/Chatbot/ResolutorFechas.php y ResolutorHoras.php, que siguen en Laravel como respaldo.

Las reglas de desempate son las mismas que en Laravel (app/Chatbot/ExtractorEntidades.php):
- si dos especialidades obtienen el mismo puntaje no se elige ninguna;
- un médico se reconoce solo con "dr/dra/doctor/doctora" delante y si el nombre es de un único médico.
"""

import re
from calendar import monthrange
from datetime import date, timedelta

import spacy

from catalogo import Catalogo, Especialidad, FuenteCatalogo, Medico
from preprocesamiento import normalizar_con_mapa

TITULOS = ["dr", "dra", "doctor", "doctora"]

# Letras iniciales en común para aceptar una palabra como especialidad ("cardiólogo" → Cardiología)
PREFIJO_ESPECIALIDAD = 6

# Largo mínimo de una palabra que inicia el nombre de la especialidad ("cardio" → Cardiología)
LARGO_MINIMO_PREFIJO = 5

# Formas comunes de pedir una especialidad sin nombrarla (clave: nombre normalizado). Solo se usan
# si esa especialidad existe en el catálogo y valen como el nombre completo.
SINONIMOS = {
    "odontologia": ["dentista", "dental"],
    "oftalmologia": ["oculista", "ojos", "vista"],
    "cardiologia": ["corazon"],
    "dermatologia": ["piel"],
    "medicina general": ["medico general", "medicina familiar"],
}

MESES = {
    "enero": 1, "febrero": 2, "marzo": 3, "abril": 4, "mayo": 5, "junio": 6, "julio": 7,
    "agosto": 8, "septiembre": 9, "setiembre": 9, "octubre": 10, "noviembre": 11, "diciembre": 12,
}

# Número ISO del día (1 = lunes)
DIAS = {"lunes": 1, "martes": 2, "miercoles": 3, "jueves": 4, "viernes": 5, "sabado": 6, "domingo": 7}

NUMEROS_DIAS = {"un": 1, "uno": 1, "dos": 2, "tres": 3, "cuatro": 4, "cinco": 5, "seis": 6, "siete": 7, "ocho": 8, "nueve": 9, "diez": 10}

NUMEROS_HORAS = {
    "una": 1, "uno": 1, "dos": 2, "tres": 3, "cuatro": 4, "cinco": 5, "seis": 6,
    "siete": 7, "ocho": 8, "nueve": 9, "diez": 10, "once": 11, "doce": 12,
}

Coincidencia = tuple[str, tuple[int, int]]  # (valor, (inicio, fin) en el texto normalizado)


# ---------------------------------------------------------------------------
# Fechas (port de ResolutorFechas.php). Reciben el texto normalizado.
# ---------------------------------------------------------------------------

def _fecha_valida(anio: int, mes: int, dia: int) -> bool:
    return 1 <= mes <= 12 and 1 <= dia <= monthrange(anio, mes)[1]


def _fecha(dia: int, mes: int, anio: int | None, hoy: date) -> str | None:
    """Sin año explícito, una fecha que ya pasó se entiende del año siguiente."""
    if anio is not None and anio < 100:
        anio += 2000
    anio_usado = anio if anio is not None else hoy.year

    if not _fecha_valida(anio_usado, mes, dia):
        return None

    fecha = date(anio_usado, mes, dia)
    if anio is None and fecha < hoy:
        if not _fecha_valida(fecha.year + 1, mes, dia):
            return None
        fecha = date(fecha.year + 1, mes, dia)

    return fecha.isoformat()


def resolver_fecha(texto: str, hoy: date) -> Coincidencia | None:
    # 20/11, 20-11 o 20/11/2026
    if m := re.search(r"\b(\d{1,2})[/-](\d{1,2})(?:[/-](\d{2,4}))?\b", texto):
        valor = _fecha(int(m[1]), int(m[2]), int(m[3]) if m[3] else None, hoy)
        return (valor, m.span()) if valor else None

    # 15 de diciembre (de 2026)
    meses = "|".join(MESES)
    if m := re.search(rf"\b(\d{{1,2}}) (?:de )?({meses})(?: (?:de |del )?(\d{{4}}))?\b", texto):
        valor = _fecha(int(m[1]), MESES[m[2]], int(m[3]) if m[3] else None, hoy)
        return (valor, m.span()) if valor else None

    if m := re.search(r"\bpasado manana\b", texto):
        return (hoy + timedelta(days=2)).isoformat(), m.span()

    # "mañana" es fecha salvo que sea la franja horaria: "en/por/de la mañana", "esta mañana"
    if m := re.search(r"(?<!la )(?<!esta )\bmanana\b", texto):
        return (hoy + timedelta(days=1)).isoformat(), m.span()

    if m := re.search(r"\bhoy\b", texto):
        return hoy.isoformat(), m.span()

    numeros = "|".join(NUMEROS_DIAS)
    if m := re.search(rf"\b(?:en|dentro de) (\d{{1,2}}|{numeros}) dias?\b", texto):
        dias = NUMEROS_DIAS.get(m[1]) or int(m[1])
        return (hoy + timedelta(days=dias)).isoformat(), m.span()

    if m := re.search(r"\b(?:la )?(?:proxima|siguiente) semana\b|\bsemana que viene\b", texto):
        return (hoy + timedelta(days=(8 - hoy.isoweekday()) % 7 or 7)).isoformat(), m.span()

    # "el viernes", "el próximo lunes": la siguiente vez que llega ese día (nunca hoy)
    dias = "|".join(DIAS)
    if m := re.search(rf"\b({dias})\b", texto):
        return (hoy + timedelta(days=(DIAS[m[1]] - hoy.isoweekday() + 7) % 7 or 7)).isoformat(), m.span()

    # "el 20" o "el día 20": ese día de este mes, o del siguiente si ya pasó
    if m := re.search(r"\bel (?:dia )?(\d{1,2})\b(?! ?(?:de la|:|am|pm|hrs?|horas?))", texto):
        dia = int(m[1])
        if _fecha_valida(hoy.year, hoy.month, dia) and date(hoy.year, hoy.month, dia) >= hoy:
            return date(hoy.year, hoy.month, dia).isoformat(), m.span()
        anio, mes = (hoy.year + 1, 1) if hoy.month == 12 else (hoy.year, hoy.month + 1)
        return (date(anio, mes, dia).isoformat(), m.span()) if _fecha_valida(anio, mes, dia) else None

    return None


# ---------------------------------------------------------------------------
# Horas (port de ResolutorHoras.php). Un número suelto ("1") no es una hora, para no
# confundirlo con el valor de los botones de opciones.
# ---------------------------------------------------------------------------

def _minutos(fraccion: str | None) -> int:
    return {"media": 30, "cuarto": 15}.get(fraccion or "", 0)


def _formatear(hora: int, minuto: int, meridiano: str | None, franja: str | None) -> str | None:
    meridiano = meridiano.replace(" ", "") if meridiano else None

    if meridiano == "pm" and hora < 12:
        hora += 12
    elif meridiano == "am" and hora == 12:
        hora = 0
    elif not meridiano and franja in ("tarde", "noche") and hora < 12:
        hora += 12
    elif not meridiano and not franja and 1 <= hora <= 6:
        # Sin "am/pm" ni franja, de 1 a 6 se entiende de la tarde (la clínica no atiende de madrugada)
        hora += 12

    if hora > 23 or minuto > 59:
        return None

    return f"{hora:02d}:{minuto:02d}"


def resolver_hora(texto: str) -> Coincidencia | None:
    if m := re.search(r"\bmediodia\b", texto):
        return "12:00", m.span()

    f = re.search(r"\b(?:de|en|por) la (manana|tarde|noche)\b", texto)
    franja = f[1] if f else None
    numeros = "|".join(NUMEROS_HORAS)

    def resultado(m: re.Match, hora: int, minuto: int, meridiano: str | None) -> Coincidencia | None:
        valor = _formatear(hora, minuto, meridiano, franja)
        return (valor, m.span()) if valor else None

    # 10:30, 10:30 am
    if m := re.search(r"\b(\d{1,2}):(\d{2})\s*(am|pm|a m|p m)?\b", texto):
        return resultado(m, int(m[1]), int(m[2]), m[3])

    # 3 pm, 10am, 3 p m
    if m := re.search(r"\b(\d{1,2})\s*(am|pm|a m|p m)\b", texto):
        return resultado(m, int(m[1]), 0, m[2])

    # a las 10, a la una, a las 4 y media
    if m := re.search(rf"\b(?:a )?las? (\d{{1,2}}|{numeros})(?: y (media|cuarto))?\b", texto):
        return resultado(m, NUMEROS_HORAS.get(m[1]) or int(m[1]), _minutos(m[2]), None)

    # 11 de la mañana, 4 y media de la tarde
    if m := re.search(rf"\b(\d{{1,2}}|{numeros})(?: y (media|cuarto))? (?:de|en|por) la (?:manana|tarde|noche)\b", texto):
        return resultado(m, NUMEROS_HORAS.get(m[1]) or int(m[1]), _minutos(m[2]), None)

    return None


# ---------------------------------------------------------------------------
# Especialidad, médico y DNI con spaCy EntityRuler
# ---------------------------------------------------------------------------

def puntaje_especialidad(texto: str, nombre: str) -> int:
    """100 si el nombre completo o un sinónimo aparece en el texto; si no, el largo de la palabra
    (5 letras o más) que inicia el nombre ("cardio") o de las letras iniciales en común, si son 6
    o más ("pediatra" → "pediatr")."""
    if any(f" {forma} " in f" {texto} " for forma in [nombre, *SINONIMOS.get(nombre, [])]):
        return 100

    puntaje = 0
    for palabra in texto.split():
        if len(palabra) < LARGO_MINIMO_PREFIJO:
            continue
        if nombre.startswith(palabra):
            puntaje = max(puntaje, len(palabra))
            continue
        comun = 0
        for a, b in zip(palabra, nombre):
            if a != b:
                break
            comun += 1
        if comun >= PREFIJO_ESPECIALIDAD:
            puntaje = max(puntaje, comun)
    return puntaje


def _patrones(catalogo: Catalogo) -> list[dict]:
    patrones: list[dict] = [{"label": "DNI", "pattern": [{"TEXT": {"REGEX": r"^\d{8}$"}}]}]

    for especialidad in catalogo.especialidades:
        nombre = especialidad.nombre_normalizado
        if not nombre:
            continue
        identificador = str(especialidad.id)
        # Nombre completo ("medicina general") y sinónimos ("dentista")
        for forma in [nombre, *SINONIMOS.get(nombre, [])]:
            patrones.append({"label": "ESPECIALIDAD", "id": identificador, "pattern": [{"LOWER": p} for p in forma.split()]})

        # Una palabra que inicia el nombre ("cardio") o que comparte sus 6 primeras letras ("cardiologo")
        primera = nombre.split()[0]
        prefijos = [re.escape(primera[:n]) for n in range(LARGO_MINIMO_PREFIJO, len(primera) + 1)]
        alternativas = []
        if prefijos:
            alternativas.append(rf"^(?:{'|'.join(prefijos)})$")
        if len(nombre) >= PREFIJO_ESPECIALIDAD and " " not in nombre[:PREFIJO_ESPECIALIDAD]:
            alternativas.append(rf"^{re.escape(nombre[:PREFIJO_ESPECIALIDAD])}")
        if alternativas:
            patrones.append({"label": "ESPECIALIDAD", "id": identificador, "pattern": [{"LOWER": {"REGEX": "|".join(alternativas)}}]})

    # Título y una o dos palabras del nombre de algún médico ("dra rios", "doctor carlos perez")
    nombres = sorted({p for medico in catalogo.medicos for p in medico.palabras if len(p) >= 3})
    if nombres:
        patrones.append({
            "label": "MEDICO",
            "pattern": [
                {"LOWER": {"IN": TITULOS}},
                {"LOWER": {"IN": nombres}},
                {"LOWER": {"IN": nombres}, "OP": "?"},
            ],
        })

    return patrones


class ExtractorEntidades:
    def __init__(self, fuente: FuenteCatalogo):
        self.fuente = fuente
        self._version: int | None = None
        self._nlp = None
        self._catalogo = Catalogo()

    def _pipeline(self):
        catalogo = self.fuente.obtener()
        if self._nlp is None or catalogo.version != self._version:
            nlp = spacy.blank("es")
            ruler = nlp.add_pipe("entity_ruler")
            ruler.add_patterns(_patrones(catalogo))
            self._nlp, self._version, self._catalogo = nlp, catalogo.version, catalogo
        return self._nlp, self._catalogo

    def extraer(self, texto: str, hoy: date) -> dict:
        """Devuelve {"entidades": {...}, "spans": [...]}. Los spans indican dónde está cada entidad
        en el texto original (inicio inclusive, fin exclusivo)."""
        normalizado, mapa = normalizar_con_mapa(texto)
        nlp, catalogo = self._pipeline()
        documento = nlp(normalizado)

        spans: list[dict] = []

        def agregar(tipo: str, inicio: int, fin: int, valor) -> None:
            original_inicio, original_fin = mapa[inicio], mapa[fin - 1] + 1
            spans.append({"tipo": tipo, "inicio": original_inicio, "fin": original_fin, "texto": texto[original_inicio:original_fin], "valor": valor})

        especialidad = self._especialidad(documento, catalogo, agregar)
        medico = self._medico(documento, catalogo, agregar)
        dni = self._dni(documento, texto, agregar)

        fecha = resolver_fecha(normalizado, hoy)
        if fecha:
            agregar("fecha", *fecha[1], fecha[0])
        hora = resolver_hora(normalizado)
        if hora:
            agregar("hora", *hora[1], hora[0])

        return {
            "entidades": {
                "especialidad": {"id": especialidad.id, "nombre": especialidad.nombre} if especialidad else None,
                "medico": {"id": medico.id, "nombre": medico.nombre_completo, "especialidad_id": medico.especialidad_id} if medico else None,
                "fecha": fecha[0] if fecha else None,
                "hora": hora[0] if hora else None,
                "dni": dni,
            },
            "spans": sorted(spans, key=lambda s: s["inicio"]),
        }

    @staticmethod
    def _especialidad(documento, catalogo: Catalogo, agregar) -> Especialidad | None:
        candidatos = [ent for ent in documento.ents if ent.label_ == "ESPECIALIDAD"]
        if not candidatos:
            return None

        # Cada palabra detectada se compara con todas las especialidades para detectar empates
        mejor, mejor_puntaje, empate, mejor_ent = None, 0, False, None
        for especialidad in catalogo.especialidades:
            nombre = especialidad.nombre_normalizado
            puntaje, ent_elegida = 0, None
            for ent in candidatos:
                p = puntaje_especialidad(ent.text, nombre)
                if p > puntaje:
                    puntaje, ent_elegida = p, ent
            if puntaje > mejor_puntaje:
                mejor, mejor_puntaje, empate, mejor_ent = especialidad, puntaje, False, ent_elegida
            elif puntaje > 0 and puntaje == mejor_puntaje:
                empate = True

        if empate or mejor is None:
            return None
        agregar("especialidad", mejor_ent.start_char, mejor_ent.end_char, mejor.nombre)
        return mejor

    @staticmethod
    def _medico(documento, catalogo: Catalogo, agregar) -> Medico | None:
        ent = next((e for e in documento.ents if e.label_ == "MEDICO"), None)
        if ent is None:
            return None

        palabras = {t.lower_ for t in ent[1:] if len(t.lower_) >= 3}
        encontrados = [m for m in catalogo.medicos if m.palabras & palabras]
        if len(encontrados) != 1:
            return None

        agregar("medico", ent.start_char, ent.end_char, encontrados[0].nombre_completo)
        return encontrados[0]

    @staticmethod
    def _dni(documento, texto: str, agregar) -> str | None:
        ent = next((e for e in documento.ents if e.label_ == "DNI"), None)
        if ent is not None:
            agregar("dni", ent.start_char, ent.end_char, ent.text)
            return ent.text

        # 8 dígitos seguidos en el original ("dni:70123456") o el mensaje entero con separadores ("70.123.456")
        if m := re.search(r"(?<!\d)\d{8}(?!\d)", texto):
            return m[0]
        digitos = re.sub(r"\D", "", texto)
        if len(digitos) == 8 and not re.search(r"[^\W\d_]", texto):
            return digitos
        return None
