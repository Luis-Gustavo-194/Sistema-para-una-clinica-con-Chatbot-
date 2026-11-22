"""Carga las variables de Clinica/.env (si existe) sin pisar las que ya define el entorno.

En Railway las variables se configuran en el servicio y este archivo no existe; en local permite
guardar DB_PASSWORD, BETO_MODELO, etc. sin exportarlas en cada terminal."""

import os
from pathlib import Path

ARCHIVO = Path(__file__).resolve().parent / ".env"


def cargar_env(archivo: Path = ARCHIVO) -> None:
    if not archivo.is_file():
        return
    for linea in archivo.read_text(encoding="utf-8").splitlines():
        linea = linea.strip()
        if not linea or linea.startswith("#") or "=" not in linea:
            continue
        clave, valor = linea.split("=", 1)
        os.environ.setdefault(clave.strip(), valor.strip().strip('"').strip("'"))


cargar_env()
