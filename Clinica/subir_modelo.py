"""Sube el modelo BETO afinado (modelo_beto/) a un repositorio privado de Hugging Face Hub.

Los pesos (~420 MB) no se guardan en Git. En producción (Railway) la API los descarga al
arrancar con las variables BETO_MODELO=<usuario>/<repositorio> y HF_TOKEN.

Uso (desde Clinica/, con un token de escritura de https://huggingface.co/settings/tokens):
    set HF_TOKEN=hf_xxx            (PowerShell: $env:HF_TOKEN = "hf_xxx")
    python subir_modelo.py <usuario>/<repositorio>
"""

import os
import sys
from pathlib import Path

from huggingface_hub import HfApi

CARPETA = Path(__file__).resolve().parent / "modelo_beto"


def main() -> None:
    if len(sys.argv) != 2 or "/" not in sys.argv[1]:
        sys.exit("Uso: python subir_modelo.py <usuario>/<repositorio>")
    if not (CARPETA / "config.json").is_file():
        sys.exit("No existe modelo_beto/. Primero ejecuta: python entrenamiento_beto.py")
    token = os.getenv("HF_TOKEN")
    if not token:
        sys.exit("Define la variable HF_TOKEN con un token de escritura de Hugging Face.")

    repositorio = sys.argv[1]
    api = HfApi(token=token)
    api.create_repo(repositorio, private=True, exist_ok=True)
    api.upload_folder(folder_path=str(CARPETA), repo_id=repositorio, commit_message="Modelo BETO afinado para el asistente de citas")
    print(f"Modelo subido a https://huggingface.co/{repositorio}")
    print(f"En Railway define: BETO_MODELO={repositorio} y HF_TOKEN=<token de lectura>")


if __name__ == "__main__":
    main()
