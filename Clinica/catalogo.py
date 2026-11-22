"""Diccionario de especialidades y médicos activos, leído de la base de datos del sistema (tarea 19).

Usa las mismas reglas que Laravel: una especialidad está activa si estado = 1 y un médico, si su
usuario está activo (Medico::scopeActivos). Se guarda en memoria durante CATALOGO_TTL segundos
para no consultar MySQL en cada mensaje. Si la base no responde, se sigue usando el último
catálogo leído y /salud informa el error.

Variables de entorno (las mismas que usa Laravel): DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME,
DB_PASSWORD y, opcionalmente, CATALOGO_TTL.
"""

import os
import threading
import time
from dataclasses import dataclass, field

import configuracion  # noqa: F401  (carga Clinica/.env)
from preprocesamiento import normalizar


@dataclass(frozen=True)
class Especialidad:
    id: int
    nombre: str

    @property
    def nombre_normalizado(self) -> str:
        return normalizar(self.nombre)


@dataclass(frozen=True)
class Medico:
    id: int
    nombres: str
    apellidos: str
    especialidad_id: int

    @property
    def nombre_completo(self) -> str:
        return f"{self.nombres} {self.apellidos}"

    @property
    def palabras(self) -> set[str]:
        """Nombres y apellidos normalizados ("Lucía Fernández" → {"lucia", "fernandez"})."""
        return set(normalizar(self.nombre_completo).split())


@dataclass(frozen=True)
class Catalogo:
    especialidades: tuple[Especialidad, ...] = ()
    medicos: tuple[Medico, ...] = ()

    @property
    def version(self) -> int:
        """Cambia cuando cambia el contenido; permite reconstruir los patrones solo si hace falta."""
        return hash((self.especialidades, self.medicos))


@dataclass
class FuenteCatalogo:
    """Lee el catálogo de MySQL con caché. `lector` permite inyectar otra fuente en las pruebas."""

    ttl: float = field(default_factory=lambda: float(os.getenv("CATALOGO_TTL", "60")))
    lector: object = None
    _catalogo: Catalogo = field(default_factory=Catalogo)
    _leido_en: float = 0.0
    _error: str | None = None
    _candado: threading.Lock = field(default_factory=threading.Lock)

    def obtener(self) -> Catalogo:
        with self._candado:
            if self._leido_en and time.monotonic() - self._leido_en < self.ttl:
                return self._catalogo
            try:
                self._catalogo = (self.lector or leer_de_mysql)()
                self._error = None
            except Exception as error:  # la BD caída no debe tumbar el motor NLP
                self._error = f"{type(error).__name__}: {error}"
            self._leido_en = time.monotonic()
            return self._catalogo

    def estado(self) -> dict:
        return {
            "especialidades": len(self._catalogo.especialidades),
            "medicos": len(self._catalogo.medicos),
            "error": self._error,
        }


def leer_de_mysql() -> Catalogo:
    import pymysql

    conexion = pymysql.connect(
        host=os.getenv("DB_HOST", "127.0.0.1"),
        port=int(os.getenv("DB_PORT", "3306")),
        database=os.getenv("DB_DATABASE", "sistema_citas_medicas"),
        user=os.getenv("DB_USERNAME", "root"),
        password=os.getenv("DB_PASSWORD", ""),
        charset="utf8mb4",
        connect_timeout=2,
        read_timeout=2,
    )
    try:
        with conexion.cursor() as cursor:
            cursor.execute("SELECT id, nombre FROM especialidades WHERE estado = 1 ORDER BY nombre")
            especialidades = tuple(Especialidad(int(i), str(n)) for i, n in cursor.fetchall())

            cursor.execute(
                "SELECT m.id, m.nombres, m.apellidos, m.especialidad_id FROM medicos m "
                "JOIN usuarios u ON u.id = m.usuario_id WHERE u.estado = 1 ORDER BY m.apellidos, m.nombres"
            )
            medicos = tuple(Medico(int(i), str(n), str(a), int(e)) for i, n, a, e in cursor.fetchall())
    finally:
        conexion.close()

    return Catalogo(especialidades, medicos)
